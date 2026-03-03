<?php

namespace App\Utility;

/**
 * Class PrestaConfig
 * Extracts database credentials from PrestaShop configuration files.
 */
class PrestaConfig
{
    /**
     * @param string $psPath
     * @return array{host: string, name: string, user: string, password: string, prefix: string, port: string}
     * @throws \Exception
     */
    public static function getDatabaseCredentials(string $psPath): array
    {
        $modernPath = $psPath . '/app/config/parameters.php';
        $legacyPath = $psPath . '/config/settings.inc.php';

        $rawHost = 'localhost';
        $rawPort = '3306';
        $name = '';
        $user = '';
        $password = '';
        $prefix = 'ps_';

        if (file_exists($modernPath)) {
            $config = require $modernPath;

            $params = $config['parameters'] ?? [];

            $rawHost = $params['database_host'] ?? 'localhost';
            $rawPort = (!empty($params['database_port'])) ? (string) $params['database_port'] : '3306';
            $name = $params['database_name'] ?? '';
            $user = $params['database_user'] ?? '';
            $password = $params['database_password'] ?? '';
            $prefix = $params['database_prefix'] ?? 'ps_';
        } elseif (file_exists($legacyPath)) {
            require_once $legacyPath;

            $rawHost = defined('_DB_SERVER_') ? _DB_SERVER_ : 'localhost';
            $name = defined('_DB_NAME_') ? _DB_NAME_ : '';
            $user = defined('_DB_USER_') ? _DB_USER_ : '';
            $password = defined('_DB_PASSWD_') ? _DB_PASSWD_ : '';
            $prefix = defined('_DB_PREFIX_') ? _DB_PREFIX_ : 'ps_';
            $rawPort = '3306';
        } else {
            throw new \Exception("PrestaShop configuration file not found at $modernPath or $legacyPath");
        }

        // Logic to split "host:port" if present
        if (strpos($rawHost, ':') !== false) {
            list($cleanHost, $portFromHost) = explode(':', $rawHost, 2);
            $rawHost = $cleanHost;
            $rawPort = $portFromHost;
        }

        return [
            'host' => $rawHost,
            'name' => $name,
            'user' => $user,
            'password' => $password,
            'prefix' => $prefix,
            'port' => $rawPort,
        ];
    }
}