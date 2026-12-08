<?php

namespace NomiraX\Blesta;

/** Blesta's Record component and models, loaded once for the plugin's library classes. */
final class Db
{
    /** @var \stdClass|null */
    private static $host;

    /** An object that carries Record and the models the plugin uses. */
    public static function host()
    {
        if (self::$host === null) {
            $host = new \stdClass();
            \Loader::loadComponents($host, ['Record']);
            \Loader::loadModels($host, [
                'Companies', 'Clients', 'Services', 'Staff',
                'SupportManager.SupportManagerTickets', 'SupportManager.SupportManagerDepartments', 'SupportManager.SupportManagerStaff',
            ]);
            self::$host = $host;
        }
        return self::$host;
    }

    public static function record()
    {
        return self::host()->Record;
    }

    public static function companyId(): int
    {
        return (int) \Configure::get('Blesta.company_id');
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
