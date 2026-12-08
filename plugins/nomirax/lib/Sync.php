<?php

namespace NomiraX\Blesta;

/** The cron (every 5 minutes): send the outbox, report health with staff and departments, hourly catch-up. */
final class Sync
{
    public static function run(bool $force = false): array
    {
        $settings = Settings::load();
        if (!$settings->isConfigured()) {
            return ['skipped' => 'not configured'];
        }
        $client = new Client($settings);
        $done = [];
        $last = strtotime(Settings::noted('last_reconcile', '1970-01-01T00:00:00Z')) ?: 0;
        if ($force || time() - $last >= 3600) {
            $done['reconciled'] = self::reconcile($settings);
        }
        $done['sent'] = Outbox::drain($client);
        $batch = [];
        try {
            $batch[] = Events::staff() + ['id' => 'sync-staff'];
        } catch (\Throwable $e) {
            Settings::note('last_error', gmdate('c') . ' staff list: ' . $e->getMessage());
        }
        try {
            $batch[] = Events::departments() + ['id' => 'sync-departments'];
        } catch (\Throwable $e) {
            Settings::note('last_error', gmdate('c') . ' departments: ' . $e->getMessage());
        }
        $batch[] = Events::heartbeat(Outbox::backlog()) + ['id' => 'heartbeat'];
        $done['results'] = $client->sendEvents($batch, 20);
        Settings::note('last_heartbeat', gmdate('c'));
        return $done;
    }

    /** Queues customer replies of open tickets NomiraX has not acknowledged (idempotent there). */
    private static function reconcile(Settings $settings): int
    {
        $tickets = Db::host()->SupportManagerTickets;
        $queued = 0;
        foreach (['open', 'awaiting_reply', 'in_progress', 'on_hold'] as $status) {
            for ($page = 1; $page <= 3; $page++) {
                $list = (array) $tickets->getList($status, null, null, $page);
                if (!$list) {
                    break;
                }
                foreach ($list as $t) {
                    $id = (int) $t->id;
                    if (!$settings->sendsDepartment((int) ($t->department_id ?? 0))) {
                        continue;
                    }
                    $first = true;
                    foreach (Events::customerReplyIds($id) as $replyId) {
                        $key = Events::replyKey($replyId);
                        if (!Outbox::isSent($key)) {
                            Outbox::record($first ? 'opened' : 'replied', ['ticketId' => $id, 'replyId' => $replyId], $key);
                            $queued++;
                        }
                        $first = false;
                    }
                }
            }
        }
        Settings::note('last_reconcile', gmdate('Y-m-d\TH:i:s\Z'));
        return $queued;
    }
}
