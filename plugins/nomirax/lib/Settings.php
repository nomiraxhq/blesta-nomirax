<?php

namespace NomiraX\Blesta;

/**
 * The plugin's settings, kept as Blesta company settings: the NomiraX API key is stored with Blesta's
 * own encryption (Companies::setSetting(..., encrypted = true)).
 */
final class Settings
{
    /** @var array */
    private $values;

    private function __construct(array $values)
    {
        $this->values = $values;
    }

    public static function load(): self
    {
        $c = Db::host()->Companies;
        $id = Db::companyId();
        $values = [];
        foreach (['nomirax_url', 'nomirax_api_key', 'nomirax_departments'] as $key) {
            $s = $c->getSetting($id, $key);
            $values[$key] = $s ? (string) ($s->value ?? '') : '';
        }
        return new self($values);
    }

    public static function save(string $url, ?string $apiKey, string $departments): void
    {
        $c = Db::host()->Companies;
        $id = Db::companyId();
        $c->setSetting($id, 'nomirax_url', rtrim(trim($url), '/'));
        if ($apiKey !== null && trim($apiKey) !== '') {
            $c->setSetting($id, 'nomirax_api_key', trim($apiKey), true);
        }
        $c->setSetting($id, 'nomirax_departments', trim($departments));
    }

    /** Small status notes for the admin page (last error, last heartbeat …). */
    public static function note(string $key, string $value): void
    {
        Db::host()->Companies->setSetting(Db::companyId(), 'nomirax_' . $key, $value);
    }

    public static function noted(string $key, string $default = '-'): string
    {
        $s = Db::host()->Companies->getSetting(Db::companyId(), 'nomirax_' . $key);
        return $s && (string) $s->value !== '' ? (string) $s->value : $default;
    }

    public function nomiraxUrl(): string
    {
        return rtrim(trim($this->values['nomirax_url'] ?? ''), '/');
    }

    public function apiKey(): string
    {
        return trim($this->values['nomirax_api_key'] ?? '');
    }

    /** @return int[] */
    public function departments(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $this->values['nomirax_departments'] ?? ''))));
    }

    public function isConfigured(): bool
    {
        return $this->nomiraxUrl() !== '' && strpos($this->apiKey(), 'nxp_') === 0;
    }

    public function sendsDepartment(int $id): bool
    {
        $only = $this->departments();
        return $id === 0 || count($only) === 0 || in_array($id, $only, true);
    }
}
