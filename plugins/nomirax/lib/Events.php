<?php

namespace NomiraX\Blesta;

/** Builds NomiraX events (ADR-023 protocol) from Blesta's Support Manager. */
final class Events
{
    public static function replyKey(int $replyId): string
    {
        return 'r' . $replyId;
    }

    /** ticket.opened / ticket.customer_replied for a customer reply; null when it is gone or not a customer reply. */
    public static function message(string $type, int $ticketId, int $replyId): ?array
    {
        $t = Db::host()->SupportManagerTickets->get($ticketId, true);
        if (!$t) {
            return null;
        }
        $reply = null;
        foreach ((array) ($t->replies ?? []) as $r) {
            if ((int) $r->id === $replyId) {
                $reply = $r;
                break;
            }
        }
        if (!$reply || ($reply->type ?? 'reply') !== 'reply' || !empty($reply->staff_id)) {
            return null;
        }
        return [
            'type' => $type,
            'ticket' => self::ticket($t),
            'client' => self::client($t),
            'message' => [
                'id' => self::replyKey($replyId),
                'body' => (string) ($reply->details ?? ''),
                'format' => 'text',
                'createdAt' => self::utc($reply->date_added ?? null),
                'attachments' => self::attachments($ticketId, $replyId),
            ],
        ];
    }

    public static function status(string $type, int $ticketId, ?int $departmentId = null): array
    {
        $ticket = ['id' => (string) $ticketId];
        $t = Db::host()->SupportManagerTickets->get($ticketId, false);
        if ($t) {
            $ticket = self::ticket($t);
        }
        if ($departmentId !== null) {
            $ticket['departmentId'] = (string) $departmentId;
        }
        return ['type' => $type, 'ticket' => $ticket];
    }

    /** Customer replies of a ticket, oldest first (for the catch-up). */
    public static function customerReplyIds(int $ticketId): array
    {
        $t = Db::host()->SupportManagerTickets->get($ticketId, true);
        $ids = [];
        foreach ((array) ($t->replies ?? []) as $r) {
            if (($r->type ?? '') === 'reply' && empty($r->staff_id)) {
                $ids[] = (int) $r->id;
            }
        }
        sort($ids);
        return $ids;
    }

    public static function staff(): array
    {
        $rows = Db::host()->SupportManagerStaff->getAll(Db::companyId());
        $staff = [];
        foreach ((array) $rows as $s) {
            $id = (int) ($s->id ?? 0);
            if ($id <= 0) {
                continue;
            }
            $name = trim(($s->first_name ?? '') . ' ' . ($s->last_name ?? ''));
            $staff[] = [
                'id' => (string) $id,
                'name' => $name !== '' ? $name : 'Staff #' . $id,
                'email' => (string) ($s->email ?? ''),
                'active' => !isset($s->status) || $s->status === 'active',
            ];
        }
        return ['type' => 'staff.synced', 'staff' => $staff];
    }

    public static function departments(): array
    {
        $rows = Db::host()->SupportManagerDepartments->getAll(Db::companyId());
        $list = [];
        foreach ((array) $rows as $d) {
            $list[] = ['id' => (string) $d->id, 'name' => (string) ($d->name ?? ('#' . $d->id))];
        }
        return ['type' => 'departments.synced', 'departments' => $list];
    }

    public static function heartbeat(int $backlog): array
    {
        $base = rtrim((string) self::systemUrl(), '/');
        return [
            'type' => 'heartbeat',
            'heartbeat' => [
                'connectorVersion' => Client::VERSION,
                'platformVersion' => defined('BLESTA_VERSION') ? substr((string) constant('BLESTA_VERSION'), 0, 32) : null,
                'outboxBacklog' => $backlog,
                'lastReconcileAt' => Settings::noted('last_reconcile', '') ?: null,
                'connectorUrl' => $base !== '' ? $base . '/plugin/nomirax/webhook/index/' : null,
            ],
        ];
    }

    /** Whether a ticket was last seen closed by the plugin (so an "open" edit means a reopen). */
    public static function wasClosed(int $ticketId): bool
    {
        $rec = Db::record();
        $key = 'closed:' . $ticketId;
        $row = $rec->select()->from('nomirax_sent')->where('company_id', '=', Db::companyId())->where('message_key', '=', $key)->fetch();
        if ($row) {
            $rec->from('nomirax_sent')->where('company_id', '=', Db::companyId())->where('message_key', '=', $key)->delete();
            return true;
        }
        return false;
    }

    public static function markClosed(int $ticketId): void
    {
        Outbox::markSent('closed:' . $ticketId);
    }

    // ───────────────────────── helpers ─────────────────────────

    private static function ticket($t): array
    {
        $out = [
            'id' => (string) $t->id,
            'number' => (string) ($t->code ?? $t->id),
            'subject' => (string) ($t->summary ?? ''),
            'priority' => self::priority((string) ($t->priority ?? '')),
            'departmentId' => (string) ($t->department_id ?? ''),
        ];
        $service = self::service((int) ($t->service_id ?? 0));
        if ($service !== null) {
            $out['service'] = $service;
        }
        return $out;
    }

    /** The service the customer picked for the ticket: package name, label (domain) and status. */
    private static function service(int $serviceId): ?array
    {
        if ($serviceId <= 0) {
            return null;
        }
        try {
            $s = Db::host()->Services->get($serviceId);
            if (!$s) {
                return null;
            }
            $package = '';
            if (isset($s->package)) {
                $package = (string) ($s->package->name ?? '');
                if ($package === '' && !empty($s->package->names)) {
                    $first = reset($s->package->names);
                    $package = (string) (is_object($first) ? ($first->name ?? '') : ($first['name'] ?? ''));
                }
            }
            $name = trim(implode(' · ', array_filter([$package, (string) ($s->name ?? '')])));
            return ['type' => 'service', 'id' => (string) $serviceId, 'name' => $name !== '' ? $name : 'Service #' . $serviceId, 'status' => (string) ($s->status ?? '')];
        } catch (\Throwable $e) {
            return null; // never block a ticket event on the service lookup
        }
    }

    private static function client($t): array
    {
        $clientId = (int) ($t->client_id ?? 0);
        if ($clientId > 0) {
            $c = Db::host()->Clients->get($clientId, false);
            if ($c) {
                return ['id' => (string) $clientId, 'email' => (string) ($c->email ?? ''), 'name' => trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? ''))];
            }
        }
        // E-mailed in by a non-client: the ticket carries the sender.
        return ['id' => null, 'email' => (string) ($t->email ?? ''), 'name' => ''];
    }

    private static function attachments(int $ticketId, int $replyId): array
    {
        $files = [];
        foreach ((array) Db::host()->SupportManagerTickets->getAttachments($ticketId, $replyId) as $a) {
            if (count($files) >= 10) {
                break;
            }
            $path = (string) ($a->file_name ?? '');
            if ($path !== '' && is_file($path) && is_readable($path) && filesize($path) <= 10 * 1024 * 1024) {
                $files[] = ['name' => (string) ($a->name ?? basename($path)), 'contentType' => null, 'contentBase64' => base64_encode((string) file_get_contents($path))];
            }
        }
        return $files;
    }

    private static function priority(string $p): string
    {
        switch ($p) {
            case 'low':
                return 'low';
            case 'high':
                return 'high';
            case 'critical':
            case 'emergency':
                return 'urgent';
        }
        return 'medium';
    }

    private static function utc($date): ?string
    {
        if (!$date) {
            return null;
        }
        $ts = strtotime((string) $date . ' UTC'); // Blesta stores dates in UTC
        return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : null;
    }

    private static function systemUrl(): string
    {
        $s = Db::host()->Companies->getSetting(Db::companyId(), 'nomirax_system_url');
        if ($s && (string) $s->value !== '') {
            return (string) $s->value;
        }
        $hostname = (string) (Db::host()->Companies->get(Db::companyId())->hostname ?? '');
        $base = defined('WEBDIR') ? (string) constant('WEBDIR') : '/';
        return $hostname !== '' ? 'https://' . $hostname . rtrim($base, '/') : '';
    }
}
