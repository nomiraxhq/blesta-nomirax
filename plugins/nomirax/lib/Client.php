<?php

namespace NomiraX\Blesta;

/** Calls NomiraX with the plugin's API key; signed over "{timestamp}.{body}" (a GET signs its path). */
final class Client
{
    public const VERSION = '0.1.0';
    public const EVENTS_PATH = '/api/v1/panel-connector/events';

    /** @var Settings */
    private $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    public static function sign(string $key, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $key);
    }

    /** @return array<string,array> results by event id */
    public function sendEvents(array $events, int $timeout = 15): array
    {
        $body = (string) json_encode(['events' => array_values($events)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $r = $this->request('POST', self::EVENTS_PATH, $body, $timeout);
        $json = json_decode($r['body'], true);
        if ($r['status'] < 200 || $r['status'] >= 300) {
            $msg = is_array($json) ? ($json['errors'][0]['message'] ?? $json['message'] ?? '') : '';
            throw new \RuntimeException('NomiraX answered ' . $r['status'] . ($msg !== '' ? ': ' . $msg : '.'));
        }
        $out = [];
        foreach (($json['data']['results'] ?? []) as $res) {
            if (isset($res['id'])) {
                $out[(string) $res['id']] = $res;
            }
        }
        return $out;
    }

    public function download(string $path): string
    {
        if (strpos($path, '/api/v1/panel-connector/attachments/') !== 0) {
            throw new \RuntimeException('Unexpected attachment path.');
        }
        $r = $this->request('GET', $path, '', 30);
        if ($r['status'] !== 200) {
            throw new \RuntimeException('NomiraX answered ' . $r['status'] . ' for an attachment.');
        }
        return $r['body'];
    }

    /** @return array{status:int, body:string} */
    private function request(string $method, string $path, string $body, int $timeout): array
    {
        if (!$this->settings->isConfigured()) {
            throw new \RuntimeException('Enter the NomiraX address and API key on the NomiraX page first.');
        }
        $key = $this->settings->apiKey();
        $ts = time();
        $ch = curl_init($this->settings->nomiraxUrl() . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-NomiraX-Key: ' . $key,
                'X-NomiraX-Timestamp: ' . $ts,
                'X-NomiraX-Signature: ' . self::sign($key, $ts, $method === 'GET' ? $path : $body),
                'User-Agent: NomiraX-Blesta/' . self::VERSION,
            ],
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        if ($out === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('NomiraX could not be reached: ' . $error);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => (string) $out];
    }
}
