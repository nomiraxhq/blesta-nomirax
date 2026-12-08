<?php
require_once dirname(__DIR__) . DS . 'lib' . DS . 'bootstrap.php';

use NomiraX\Blesta\Client;
use NomiraX\Blesta\Outbox;
use NomiraX\Blesta\Settings;
use NomiraX\Blesta\Sync;

/**
 * Tools > NomiraX: the settings (NomiraX address and API key, departments), the connection status
 * and the Test connection / retry buttons.
 */
class AdminMain extends NomiraxController
{
    public function index()
    {
        $notice = '';
        if (!empty($this->post['nomirax_action'])) {
            try {
                switch ($this->post['nomirax_action']) {
                    case 'save':
                        $url = trim((string) ($this->post['nomirax_url'] ?? ''));
                        if ($url !== '' && stripos($url, 'https://') !== 0) {
                            throw new \RuntimeException('The NomiraX address must start with https://');
                        }
                        $key = trim((string) ($this->post['nomirax_api_key'] ?? ''));
                        if ($key !== '' && strpos($key, 'nxp_') !== 0) {
                            throw new \RuntimeException('The NomiraX API key starts with nxp_; copy it from Integrations > Blesta in NomiraX.');
                        }
                        Settings::save($url, $key, (string) ($this->post['nomirax_departments'] ?? ''));
                        $notice = $this->alert('success', 'Saved.');
                        break;
                    case 'test':
                        $r = Sync::run(true);
                        $bad = array_filter((array) ($r['results'] ?? []), function ($x) {
                            return empty($x['ok']);
                        });
                        $notice = $bad
                            ? $this->alert('warning', 'NomiraX answered, but refused part of the test: ' . (reset($bad)['error'] ?? 'unknown'))
                            : $this->alert('success', 'Connected. NomiraX received the staff list, the departments and the plugin\'s address.');
                        break;
                    case 'retry':
                        Outbox::retryFailed();
                        Sync::run();
                        $notice = $this->alert('info', 'Refused events queued again.');
                        break;
                }
            } catch (\Throwable $e) {
                Settings::note('last_error', gmdate('c') . ' ' . $e->getMessage());
                $notice = $this->alert('danger', $e->getMessage());
            }
        }

        $s = Settings::load();
        $e = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };
        $html = $notice;
        if (!$s->isConfigured()) {
            $html .= $this->alert('warning', 'Not connected yet. In NomiraX open Integrations > Blesta, connect this panel and copy the NomiraX address and the API key (it starts with nxp_) into the form below. The plugin works only with that key.');
        }
        $html .= '<form method="post" class="form" style="max-width:760px">'
            . '<input type="hidden" name="_csrf_token" value="' . $e($this->getCsrfToken()) . '">'
            . '<input type="hidden" name="nomirax_action" value="save">'
            . '<div class="form-group"><label>NomiraX address</label><input class="form-control" name="nomirax_url" value="' . $e($s->nomiraxUrl()) . '" placeholder="https://yourcompany.nomirax.com"></div>'
            . '<div class="form-group"><label>NomiraX API key</label><input class="form-control" type="password" name="nomirax_api_key" value="" placeholder="' . ($s->isConfigured() ? $e(substr($s->apiKey(), 0, 12)) . '… (leave empty to keep)' : 'nxp_…') . '"></div>'
            . '<div class="form-group"><label>Departments (optional, comma-separated IDs; empty = all)</label><input class="form-control" name="nomirax_departments" value="' . $e(implode(',', $s->departments())) . '"></div>'
            . '<button class="btn btn-primary" type="submit">Save</button></form>';

        $rows = [
            'Plugin version' => Client::VERSION,
            'Last event delivered' => Settings::noted('last_success'),
            'Last heartbeat' => Settings::noted('last_heartbeat'),
            'Last catch-up' => Settings::noted('last_reconcile'),
            'Waiting to be sent' => $s->isConfigured() ? (string) Outbox::backlog() : '-',
            'Last error' => Settings::noted('last_error'),
        ];
        $html .= '<table class="table" style="max-width:760px;margin-top:18px"><tbody>';
        foreach ($rows as $k => $v) {
            $html .= '<tr><th style="width:220px">' . $e($k) . '</th><td>' . $e($v) . '</td></tr>';
        }
        $html .= '</tbody></table>';
        if ($s->isConfigured()) {
            $html .= $this->button('test', 'Test connection');
            $failed = Outbox::failed();
            if ($failed) {
                $html .= '<h4>Refused by NomiraX</h4><table class="table"><tbody>';
                foreach ($failed as $f) {
                    $html .= '<tr><td>' . $e($f->kind) . '</td><td>' . $e($f->created_at) . ' UTC</td><td>' . $e($f->error) . '</td></tr>';
                }
                $html .= '</tbody></table>' . $this->button('retry', 'Retry refused events');
            }
        }
        $html .= '<p style="margin-top:16px;color:#777">Replies written in NomiraX appear here as staff replies under the agent\'s own Blesta staff account. Map each staff member to their NomiraX agent on the Staff tab of the Blesta integration in NomiraX. Blesta\'s cron must run.</p>';
        $this->set('html', $html);
    }

    private function button(string $action, string $label): string
    {
        return '<form method="post" style="display:inline-block;margin-right:6px">'
            . '<input type="hidden" name="_csrf_token" value="' . htmlspecialchars($this->getCsrfToken(), ENT_QUOTES) . '">'
            . '<input type="hidden" name="nomirax_action" value="' . htmlspecialchars($action, ENT_QUOTES) . '">'
            . '<button class="btn btn-default" type="submit">' . htmlspecialchars($label, ENT_QUOTES) . '</button></form>';
    }

    private function getCsrfToken(): string
    {
        // Blesta checks _csrf_token on staff POSTs; Form::getCsrfToken exists in Blesta 4+.
        if (!isset($this->Form)) {
            Loader::loadHelpers($this, ['Form']);
        }
        return method_exists($this->Form, 'getCsrfToken') ? (string) $this->Form->getCsrfToken() : '';
    }

    private function alert(string $type, string $text): string
    {
        return '<div class="alert alert-' . $type . '">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</div>';
    }
}
