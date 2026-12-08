<?php

namespace NomiraX\Blesta;

/**
 * What NomiraX sends (POST {blesta}/plugin/nomirax/webhook/index/): ticket.reply, ticket.close,
 * ticket.reopen, signed with the plugin's API key. A reply is added through Support Manager's own
 * model, in a transaction, under the agent's own Blesta staff id, and Blesta e-mails the customer.
 * Every delivery is answered idempotently by its X-NomiraX-Delivery id.
 */
final class Inbound
{
    public const MAX_SKEW_SECONDS = 300;

    /** True while the plugin itself writes to a ticket, so its own events are not sent back. */
    public static $writing = false;

    /** @return array{0:int,1:array} */
    public function handle(string $body, string $timestamp, string $signature, string $deliveryId): array
    {
        $settings = Settings::load();
        if (!$settings->isConfigured()) {
            return [503, ['ok' => false, 'error' => 'The NomiraX plugin is not configured.']];
        }
        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::MAX_SKEW_SECONDS) {
            return [401, ['ok' => false, 'error' => 'Missing or stale timestamp; check the server clock.']];
        }
        if ($signature === '' || !hash_equals(Client::sign($settings->apiKey(), (int) $timestamp, $body), trim($signature))) {
            return [401, ['ok' => false, 'error' => 'Invalid signature: the API key in the plugin does not match NomiraX.']];
        }
        $payload = json_decode($body, true);
        if (!is_array($payload)) {
            return [400, ['ok' => false, 'error' => 'The body is not JSON.']];
        }
        $deliveryId = $deliveryId !== '' ? $deliveryId : (string) ($payload['deliveryId'] ?? '');
        if ($deliveryId === '' || strlen($deliveryId) > 64) {
            return [400, ['ok' => false, 'error' => 'Missing delivery id.']];
        }
        $rec = Db::record();
        $seen = $rec->select()->from('nomirax_deliveries')->where('delivery_id', '=', $deliveryId)->fetch();
        if ($seen) {
            return [200, ((array) json_decode((string) $seen->answer, true)) + ['duplicate' => true]];
        }

        $ticketId = (int) ($payload['ticket']['panelTicketId'] ?? 0);
        $tickets = Db::host()->SupportManagerTickets;
        $ticket = $ticketId > 0 ? $tickets->get($ticketId, false) : null;
        if (!$ticket) {
            return [404, ['ok' => false, 'error' => 'No Blesta ticket ' . $ticketId . '.']];
        }

        self::$writing = true;
        try {
            switch ((string) ($payload['event'] ?? '')) {
                case 'ticket.reply':
                    $answer = $this->reply($settings, $ticketId, (array) ($payload['message'] ?? []));
                    break;
                case 'ticket.close':
                    if (($ticket->status ?? '') !== 'closed') {
                        $tickets->close($ticketId);
                    }
                    Events::markClosed($ticketId);
                    $answer = $this->errorsOr($tickets, [200, ['ok' => true]]);
                    break;
                case 'ticket.reopen':
                    if (($ticket->status ?? '') === 'closed') {
                        $tickets->edit($ticketId, ['status' => 'open']);
                    }
                    $answer = $this->errorsOr($tickets, [200, ['ok' => true]]);
                    break;
                default:
                    $answer = [400, ['ok' => false, 'error' => 'Unknown event.']];
            }
        } catch (\Throwable $e) {
            $answer = [500, ['ok' => false, 'error' => $e->getMessage()]];
        } finally {
            self::$writing = false;
        }
        if ($answer[0] === 200) {
            $rec->insert('nomirax_deliveries', ['delivery_id' => $deliveryId, 'company_id' => Db::companyId(), 'answer' => json_encode($answer[1]), 'received_at' => Db::now()]);
        }
        return $answer;
    }

    /** @return array{0:int,1:array} */
    private function reply(Settings $settings, int $ticketId, array $message): array
    {
        $staffId = (int) ($message['staffId'] ?? 0);
        if ($staffId <= 0 || !Db::host()->Staff->get($staffId)) {
            return [422, ['ok' => false, 'error' => 'Blesta has no staff member ' . $staffId . ' to write the reply as. Check the staff mapping in NomiraX.']];
        }
        $text = trim((string) ($message['body'] ?? ''));
        $client = new Client($settings);
        $tmp = [];
        $files = ['attachment' => ['name' => [], 'type' => [], 'tmp_name' => [], 'error' => [], 'size' => []]];
        foreach ((array) ($message['attachments'] ?? []) as $a) {
            if (empty($a['path'])) {
                continue;
            }
            $path = tempnam(sys_get_temp_dir(), 'nmx');
            file_put_contents($path, $client->download((string) $a['path']));
            $tmp[] = $path;
            $files['attachment']['name'][] = (string) ($a['name'] ?? 'file');
            $files['attachment']['type'][] = (string) ($a['contentType'] ?? 'application/octet-stream');
            $files['attachment']['tmp_name'][] = $path;
            $files['attachment']['error'][] = 0;
            $files['attachment']['size'][] = filesize($path);
        }
        if ($text === '' && !$tmp) {
            return [400, ['ok' => false, 'error' => 'The reply is empty.']];
        }
        try {
            $replyId = $this->addReply($ticketId, $staffId, $text !== '' ? $text : '-', $tmp ? $files : null);
            if ($replyId === null && $tmp) {
                // Support Manager may accept only real HTTP uploads: post the reply without the files rather than lose it.
                $replyId = $this->addReply($ticketId, $staffId, $text . "\n\n(" . count($tmp) . ' attachment(s) are on the ticket in NomiraX.)', null);
            }
        } finally {
            foreach ($tmp as $p) {
                @unlink($p);
            }
        }
        if ($replyId === null) {
            $errors = Db::host()->SupportManagerTickets->errors();
            return [422, ['ok' => false, 'error' => 'Blesta refused the reply: ' . json_encode($errors)]];
        }
        Db::host()->SupportManagerTickets->sendEmail($replyId);
        return [200, ['ok' => true, 'panelMessageId' => Events::replyKey($replyId)]];
    }

    private function addReply(int $ticketId, int $staffId, string $text, ?array $files): ?int
    {
        $rec = Db::record();
        $tickets = Db::host()->SupportManagerTickets;
        // Support Manager expects addReply to run inside a transaction (its docblock).
        $rec->begin();
        $replyId = $tickets->addReply($ticketId, ['staff_id' => $staffId, 'type' => 'reply', 'details' => $text, 'status' => 'awaiting_reply'], $files);
        if ($tickets->errors() || !$replyId) {
            $rec->rollBack();
            return null;
        }
        $rec->commit();
        return (int) $replyId;
    }

    /** @return array{0:int,1:array} */
    private function errorsOr($tickets, array $ok): array
    {
        $errors = $tickets->errors();
        return $errors ? [422, ['ok' => false, 'error' => 'Blesta refused the change: ' . json_encode($errors)]] : $ok;
    }
}
