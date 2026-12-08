<?php
/**
 * NomiraX for Blesta
 *
 * Your customers keep opening and answering support tickets in the Blesta client area (Support
 * Manager); your agents answer them from NomiraX. Replies written in NomiraX are added as staff
 * replies under the agent's own Blesta staff account and Blesta sends its usual e-mail.
 *
 * Works only with an API key issued on the Blesta integration's screen in NomiraX
 * (Integrations > Blesta); every call in both directions is signed with it.
 *
 * @license MIT
 */

use Blesta\Core\Util\Events\Common\EventInterface;

require_once __DIR__ . DS . 'lib' . DS . 'bootstrap.php';

class NomiraxPlugin extends Plugin
{
    private const CRON_KEY = 'nomirax_sync';
    private const CRON_DIR = 'nomirax';

    public function __construct()
    {
        Language::loadLang('nomirax_plugin', null, __DIR__ . DS . 'language' . DS);
        $this->loadConfig(__DIR__ . DS . 'config.json');
    }

    public function install($plugin_id)
    {
        Loader::loadComponents($this, ['Input', 'Record']);
        try {
            $this->Record->setField('id', ['type' => 'int', 'size' => 10, 'unsigned' => true, 'auto_increment' => true])
                ->setField('company_id', ['type' => 'int', 'size' => 10, 'unsigned' => true])
                ->setField('kind', ['type' => 'varchar', 'size' => 32])
                ->setField('data', ['type' => 'text'])
                ->setField('message_key', ['type' => 'varchar', 'size' => 80, 'is_null' => true, 'default' => null])
                ->setField('attempts', ['type' => 'int', 'size' => 10, 'unsigned' => true, 'default' => 0])
                ->setField('next_at', ['type' => 'datetime'])
                ->setField('status', ['type' => 'varchar', 'size' => 16, 'default' => 'pending'])
                ->setField('error', ['type' => 'text', 'is_null' => true, 'default' => null])
                ->setField('created_at', ['type' => 'datetime'])
                ->setKey(['id'], 'primary')
                ->setKey(['company_id', 'status', 'next_at'], 'index')
                ->create('nomirax_outbox', true);

            $this->Record->setField('company_id', ['type' => 'int', 'size' => 10, 'unsigned' => true])
                ->setField('message_key', ['type' => 'varchar', 'size' => 80])
                ->setField('sent_at', ['type' => 'datetime'])
                ->setKey(['company_id', 'message_key'], 'primary')
                ->create('nomirax_sent', true);

            $this->Record->setField('delivery_id', ['type' => 'varchar', 'size' => 64])
                ->setField('company_id', ['type' => 'int', 'size' => 10, 'unsigned' => true])
                ->setField('answer', ['type' => 'text'])
                ->setField('received_at', ['type' => 'datetime'])
                ->setKey(['delivery_id'], 'primary')
                ->create('nomirax_deliveries', true);
        } catch (Exception $e) {
            $this->Input->setErrors(['db' => ['create' => $e->getMessage()]]);
            return;
        }
        $this->addCronTask();
    }

    public function upgrade($current_version, $plugin_id)
    {
        $this->addCronTask();
    }

    public function uninstall($plugin_id, $last_instance)
    {
        Loader::loadModels($this, ['CronTasks']);
        $run = $this->CronTasks->getTaskRunByKey(self::CRON_KEY, self::CRON_DIR, false, 'plugin');
        if ($run) {
            $this->CronTasks->deleteTaskRun($run->task_run_id);
        }
        if ($last_instance) {
            $task = $this->CronTasks->getByKey(self::CRON_KEY, self::CRON_DIR, 'plugin');
            if ($task) {
                $this->CronTasks->deleteTask($task->id, 'plugin', self::CRON_DIR);
            }
            // The outbox and the delivery log are kept on purpose (events must not be lost);
            // drop the nomirax_* tables by hand to remove everything.
        }
    }

    public function getActions()
    {
        return [[
            'action' => 'nav_secondary_staff',
            'uri' => 'plugin/nomirax/admin_main/',
            'name' => 'NomiraxPlugin.nav',
            'options' => ['parent' => 'tools/'],
        ]];
    }

    public function getPermissions()
    {
        return [[
            'group_alias' => 'nomirax.admin_main',
            'name' => Language::_('NomiraxPlugin.nav', true),
            'alias' => 'nomirax.admin_main',
            'action' => '*',
        ]];
    }

    public function getPermissionGroups()
    {
        return [[
            'name' => Language::_('NomiraxPlugin.name', true),
            'level' => 'staff',
            'alias' => 'nomirax.admin_main',
        ]];
    }

    /** Support Manager events (Blesta 5.12+). */
    public function getEvents()
    {
        return [
            ['event' => 'SupportManager.addReplyAfter', 'callback' => ['this', 'onReply']],
            ['event' => 'SupportManager.editTicketAfter', 'callback' => ['this', 'onEdit']],
        ];
    }

    /** A reply was added: a customer's (new ticket or reply) is queued; staff replies and notes are not. */
    public function onReply(EventInterface $event)
    {
        $p = (array) $event->getParams();
        $vars = (array) ($p['vars'] ?? []);
        if (\NomiraX\Blesta\Inbound::$writing) {
            return; // the reply NomiraX itself is writing
        }
        if (($vars['type'] ?? 'reply') !== 'reply' || !empty($vars['staff_id'])) {
            return;
        }
        $ticketId = (int) ($p['ticket_id'] ?? 0);
        $replyId = (int) ($p['reply_id'] ?? 0);
        if ($ticketId > 0 && $replyId > 0 && \NomiraX\Blesta\Settings::load()->sendsDepartment((int) ($vars['department_id'] ?? 0))) {
            \NomiraX\Blesta\Outbox::record(
                !empty($p['new_ticket']) ? 'opened' : 'replied',
                ['ticketId' => $ticketId, 'replyId' => $replyId],
                \NomiraX\Blesta\Events::replyKey($replyId)
            );
        }
    }

    /** A ticket was edited: closed → closed; open/in progress after being closed → reopened; trash → deleted; department. */
    public function onEdit(EventInterface $event)
    {
        if (\NomiraX\Blesta\Inbound::$writing) {
            return;
        }
        $p = (array) $event->getParams();
        $vars = (array) ($p['vars'] ?? []);
        $ticketId = (int) ($p['ticket_id'] ?? 0);
        $settings = \NomiraX\Blesta\Settings::load();
        if ($ticketId <= 0 || !$settings->isConfigured() || !$settings->sendsDepartment((int) ($vars['department_id'] ?? 0))) {
            return;
        }
        $status = (string) ($vars['status'] ?? '');
        if ($status === 'closed') {
            \NomiraX\Blesta\Outbox::record('closed', ['ticketId' => $ticketId]);
        } elseif ($status === 'trash') {
            \NomiraX\Blesta\Outbox::record('deleted', ['ticketId' => $ticketId]);
        } elseif ($status === 'open' && \NomiraX\Blesta\Events::wasClosed($ticketId)) {
            \NomiraX\Blesta\Outbox::record('reopened', ['ticketId' => $ticketId]);
        }
        if (!empty($vars['department_id'])) {
            \NomiraX\Blesta\Outbox::recordDepartment($ticketId, (int) $vars['department_id']);
        }
    }

    public function cron($key)
    {
        if ($key === self::CRON_KEY) {
            try {
                \NomiraX\Blesta\Sync::run();
            } catch (\Throwable $e) {
                \NomiraX\Blesta\Settings::note('last_error', gmdate('c') . ' ' . $e->getMessage());
            }
        }
    }

    private function addCronTask()
    {
        Loader::loadModels($this, ['CronTasks']);
        $task = $this->CronTasks->getByKey(self::CRON_KEY, self::CRON_DIR, 'plugin');
        $taskId = $task ? $task->id : $this->CronTasks->add([
            'key' => self::CRON_KEY,
            'dir' => self::CRON_DIR,
            'task_type' => 'plugin',
            'name' => 'NomiraxPlugin.cron.sync_name',
            'description' => 'NomiraxPlugin.cron.sync_desc',
            'type' => 'interval',
        ]);
        if ($taskId && !$this->CronTasks->getTaskRunByKey(self::CRON_KEY, self::CRON_DIR, false, 'plugin')) {
            $this->CronTasks->addTaskRun($taskId, ['enabled' => 1, 'interval' => 5]);
        }
    }
}
