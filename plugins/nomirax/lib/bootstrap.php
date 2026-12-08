<?php
foreach (['Db', 'Settings', 'Client', 'Events', 'Outbox', 'Inbound', 'Sync'] as $nomiraxClass) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . $nomiraxClass . '.php';
}
unset($nomiraxClass);
