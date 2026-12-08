<?php

namespace NomiraX\Blesta;

/**
 * Events waiting to reach NomiraX (table nomirax_outbox). Events only record here; the cron (every
 * 5 minutes) builds and sends them, so a slow NomiraX never slows the customer's page. NomiraX
 * answers every event idempotently, so a retry is always safe.
 */
final class Outbox
{
    private const BATCH = 20;

    public static function record(string $kind, array $data, ?string $messageKey = null): void
    {
        try {
            if (!Settings::load()->isConfigured()) {
                return;
            }
            $rec = Db::record();
            if ($messageKey !== null) {
                if (self::isSent($messageKey)) {
                    return;
                }
                $queued = $rec->select(['id'])->from('nomirax_outbox')->where('company_id', '=', Db::companyId())
                    ->where('message_key', '=', $messageKey)->where('status', '=', 'pending')->fetch();
                if ($queued) {
                    return;
                }
            }
            if ($kind === 'closed') {
                Events::markClosed((int) ($data['ticketId'] ?? 0));
            }
            $rec->insert('nomirax_outbox', [
                'company_id' => Db::companyId(), 'kind' => $kind, 'data' => json_encode($data), 'message_key' => $messageKey,
                'attempts' => 0, 'next_at' => Db::now(), 'status' => 'pending', 'created_at' => Db::now(),
            ]);
        } catch (\Throwable $e) {
            Settings::note('last_error', gmdate('c') . ' could not queue: ' . $e->getMessage());
        }
    }

    /** A department change, once per ticket and department. */
    public static function recordDepartment(int $ticketId, int $departmentId): void
    {
        $key = 'dept:' . $ticketId . ':' . $departmentId;
        if (!self::isSent($key)) {
            self::markSent($key);
            self::record('department', ['ticketId' => $ticketId, 'departmentId' => $departmentId]);
        }
    }

    public static function isSent(string $key): bool
    {
        return (bool) Db::record()->select(['message_key'])->from('nomirax_sent')
            ->where('company_id', '=', Db::companyId())->where('message_key', '=', $key)->fetch();
    }

    public static function markSent(string $key): void
    {
        if (!self::isSent($key)) {
            Db::record()->insert('nomirax_sent', ['company_id' => Db::companyId(), 'message_key' => $key, 'sent_at' => Db::now()]);
        }
    }

    public static function backlog(): int
    {
        return (int) Db::record()->select()->from('nomirax_outbox')->where('company_id', '=', Db::companyId())
            ->where('status', '=', 'pending')->numResults();
    }

    public static function failed(): array
    {
        return (array) Db::record()->select()->from('nomirax_outbox')->where('company_id', '=', Db::companyId())
            ->where('status', '=', 'failed')->order(['id' => 'DESC'])->limit(20)->fetchAll();
    }

    public static function retryFailed(): void
    {
        Db::record()->where('company_id', '=', Db::companyId())->where('status', '=', 'failed')
            ->update('nomirax_outbox', ['status' => 'pending', 'next_at' => Db::now()]);
    }

    /** Builds and sends what is due. Returns how many went through. */
    public static function drain(Client $client, int $limit = 100): int
    {
        $rows = (array) Db::record()->select()->from('nomirax_outbox')->where('company_id', '=', Db::companyId())
            ->where('status', '=', 'pending')->where('next_at', '<=', Db::now())->order(['id' => 'ASC'])->limit($limit)->fetchAll();
        $sent = 0;
        foreach (array_chunk($rows, self::BATCH) as $chunk) {
            $events = [];
            $byId = [];
            foreach ($chunk as $row) {
                try {
                    $event = self::build($row);
                } catch (\Throwable $e) {
                    self::retry($row, $e->getMessage());
                    continue;
                }
                if ($event === null) {
                    self::delete($row);
                    continue;
                }
                $event['id'] = 'ob-' . $row->id;
                $events[] = $event;
                $byId[$event['id']] = $row;
            }
            if (!$events) {
                continue;
            }
            try {
                $results = $client->sendEvents($events, 20);
            } catch (\Throwable $e) {
                foreach ($byId as $row) {
                    self::retry($row, $e->getMessage());
                }
                Settings::note('last_error', gmdate('c') . ' ' . $e->getMessage());
                break;
            }
            foreach ($byId as $eid => $row) {
                $res = $results[$eid] ?? null;
                if ($res !== null && !empty($res['ok'])) {
                    if ($row->message_key !== null) {
                        self::markSent($row->message_key);
                    }
                    self::delete($row);
                    $sent++;
                } elseif ($res !== null && empty($res['retry'])) {
                    Db::record()->where('id', '=', $row->id)->update('nomirax_outbox', [
                        'status' => 'failed', 'attempts' => $row->attempts + 1, 'error' => substr((string) ($res['error'] ?? 'refused'), 0, 1000),
                    ]);
                } else {
                    self::retry($row, (string) ($res['error'] ?? 'No result for this event.'));
                }
            }
        }
        if ($sent > 0) {
            Settings::note('last_success', gmdate('c'));
        }
        return $sent;
    }

    private static function build($row): ?array
    {
        $d = (array) json_decode((string) $row->data, true);
        $ticketId = (int) ($d['ticketId'] ?? 0);
        switch ($row->kind) {
            case 'opened':
                return Events::message('ticket.opened', $ticketId, (int) $d['replyId']);
            case 'replied':
                return Events::message('ticket.customer_replied', $ticketId, (int) $d['replyId']);
            case 'closed':
                return Events::status('ticket.closed', $ticketId);
            case 'reopened':
                return Events::status('ticket.reopened', $ticketId);
            case 'department':
                return Events::status('ticket.department_changed', $ticketId, (int) $d['departmentId']);
            case 'deleted':
                return ['type' => 'ticket.deleted', 'ticket' => ['id' => (string) $ticketId]];
        }
        return null;
    }

    private static function retry($row, string $error): void
    {
        $attempts = (int) $row->attempts + 1;
        $minutes = min(60, (int) pow(2, max(0, $attempts - 1)));
        Db::record()->where('id', '=', $row->id)->update('nomirax_outbox', [
            'attempts' => $attempts, 'next_at' => gmdate('Y-m-d H:i:s', time() + 60 * $minutes), 'error' => substr($error, 0, 1000),
        ]);
    }

    private static function delete($row): void
    {
        Db::record()->from('nomirax_outbox')->where('id', '=', $row->id)->delete();
    }
}
