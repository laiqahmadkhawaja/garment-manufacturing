<?php
/**
 * Universal Hardware-Locked License Engine (ECDSA P-256 + One-Time TOFU Auto-Bind)
 */
declare(strict_types=1);

require_once __DIR__ . '/license_public_key.php';

if (!defined('LICENSE_APP_NAME')) define('LICENSE_APP_NAME', 'SMARTFIT Garment ERP');
if (!defined('LICENSE_PRODUCT_CODE')) define('LICENSE_PRODUCT_CODE', 'GARMENT-ERP-V1');
if (!defined('LICENSE_SYSTEM_PREFIX')) define('LICENSE_SYSTEM_PREFIX', 'GAR');
if (!defined('LICENSE_STORAGE_PATH')) define('LICENSE_STORAGE_PATH', __DIR__ . '/../storage/license.key');
if (!defined('LICENSE_PRIVATE_KEY_PATH')) define('LICENSE_PRIVATE_KEY_PATH', __DIR__ . '/../keygen/keys/private.pem');
if (!defined('LICENSE_LEDGER_PATH')) define('LICENSE_LEDGER_PATH', __DIR__ . '/../keygen/issued_licenses.json');

class LicenseEngine
{
    private static ?array $hwCache = null;

    private static function b64uEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function b64uDecode(string $data): string|false
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        return base64_decode(strtr($data, '-_', '+/'), true);
    }

    private static function tofuSecret(): string
    {
        return hash('sha256', LICENSE_PUBLIC_KEY_PEM . '|' . LICENSE_PRODUCT_CODE . '|TOFU_AUTO_BIND_V1', true);
    }

    private static function normalizeSystemKey(string $key): string
    {
        $key = strtoupper(trim($key));
        return preg_replace('/^[A-Z0-9]+-/', '', $key) ?: $key;
    }

    public static function getHardwareInfo(bool $forceRefresh = false): array
    {
        if (self::$hwCache !== null && !$forceRefresh) {
            return self::$hwCache;
        }

        $machineGuid = '';
        $boardUuid = '';
        $macs = [];
        $ips = [];
        $hostname = (string)(gethostname() ?: php_uname('n') ?: 'unknown-host');

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            // 1. Windows MachineGuid
            $regOut = @shell_exec('reg query "HKLM\\SOFTWARE\\Microsoft\\Cryptography" /v MachineGuid 2>NUL');
            if (is_string($regOut) && preg_match('/MachineGuid\s+REG_SZ\s+([^\r\n]+)/i', $regOut, $m)) {
                $machineGuid = strtolower(trim($m[1]));
            }

            // 2. Motherboard / SMBIOS UUID
            $psUuid = @shell_exec('powershell -NoProfile -Command "(Get-CimInstance Win32_ComputerSystemProduct).UUID" 2>NUL');
            if (!is_string($psUuid) || trim($psUuid) === '') {
                $psUuid = @shell_exec('wmic csproduct get uuid 2>NUL');
                if (is_string($psUuid)) {
                    $lines = array_values(array_filter(array_map('trim', explode("\n", $psUuid)), static fn($l) => $l !== '' && stripos($l, 'uuid') === false));
                    $psUuid = $lines[0] ?? '';
                }
            }
            if (is_string($psUuid)) {
                $boardUuid = strtolower(trim($psUuid));
            }

            // 3. Physical MAC addresses
            $getmac = @shell_exec('getmac /fo csv /nh 2>NUL');
            if (is_string($getmac)) {
                foreach (explode("\n", $getmac) as $line) {
                    if (preg_match('/([0-9A-F]{2}[:-]){5}[0-9A-F]{2}/i', $line, $m)) {
                        $mac = strtoupper(str_replace('-', ':', $m[0]));
                        if ($mac !== '00:00:00:00:00:00') {
                            $macs[$mac] = true;
                        }
                    }
                }
            }
        } else {
            // Linux / macOS
            foreach (['/etc/machine-id', '/var/lib/dbus/machine-id'] as $p) {
                if (@is_readable($p)) {
                    $machineGuid = strtolower(trim((string)@file_get_contents($p)));
                    if ($machineGuid !== '') break;
                }
            }
            if (@is_readable('/sys/class/dmi/id/product_uuid')) {
                $boardUuid = strtolower(trim((string)@file_get_contents('/sys/class/dmi/id/product_uuid')));
            }
            foreach ((array)@glob('/sys/class/net/*/address') as $nicFile) {
                if (strpos($nicFile, '/lo/') !== false) continue;
                $mac = strtoupper(trim((string)@file_get_contents($nicFile)));
                if (preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac) && $mac !== '00:00:00:00:00:00') {
                    $macs[$mac] = true;
                }
            }
        }

        // Local server IPs
        $resolvedIps = @gethostbynamel($hostname);
        if (is_array($resolvedIps)) {
            foreach ($resolvedIps as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $ip !== '127.0.0.1') {
                    $ips[$ip] = true;
                }
            }
        }
        if (!empty($_SERVER['SERVER_ADDR']) && filter_var($_SERVER['SERVER_ADDR'], FILTER_VALIDATE_IP)) {
            $ips[$_SERVER['SERVER_ADDR']] = true;
        }

        $macList = array_keys($macs);
        sort($macList);
        $ipList = array_keys($ips);

        $fingerprintSeed = implode('|', [
            $machineGuid ?: 'no-guid',
            $boardUuid ?: 'no-uuid',
            $macList[0] ?? 'no-mac',
            strtolower($hostname),
        ]);
        $hex20 = strtoupper(substr(hash('sha256', $fingerprintSeed), 0, 20));
        $formatted = implode('-', str_split($hex20, 4));
        $prefix = strtoupper(trim((string)LICENSE_SYSTEM_PREFIX)) ?: 'SYS';

        self::$hwCache = [
            'system_key' => $prefix . '-' . $formatted,
            'hex' => $hex20,
            'machine_guid' => $machineGuid,
            'board_uuid' => $boardUuid,
            'primary_mac' => $macList[0] ?? '',
            'macs' => $macList,
            'server_ips' => $ipList,
            'hostname' => $hostname,
            'static_lock_mac' => '',
            'static_lock_ip' => '',
        ];
        return self::$hwCache;
    }

    public static function getSystemKey(): string
    {
        return self::getHardwareInfo()['system_key'];
    }

    public static function generateLicense(string $systemKey, string $clientName, string $plan = 'monthly', int $customDays = 30, array $options = []): string
    {
        if (!is_file(LICENSE_PRIVATE_KEY_PATH)) {
            throw new RuntimeException('Private signing key not found at ' . LICENSE_PRIVATE_KEY_PATH);
        }
        $privPem = (string)file_get_contents(LICENSE_PRIVATE_KEY_PATH);
        $privKey = openssl_pkey_get_private($privPem);
        if (!$privKey) {
            throw new RuntimeException('Failed to load private signing key.');
        }

        $issuedAt = date('Y-m-d');
        $planLower = strtolower(trim($plan));
        $isLifetime = ($planLower === 'lifetime');
        $days = match ($planLower) {
            'monthly' => 30,
            'yearly' => 365,
            'custom' => max(1, min(3650, $customDays)),
            'lifetime' => 0,
            default => 30,
        };
        $expiresAt = $isLifetime ? 'LIFETIME' : date('Y-m-d', strtotime("+{$days} days"));
        $planLabel = match ($planLower) {
            'monthly' => 'Monthly',
            'yearly' => 'Yearly',
            'lifetime' => 'Lifetime',
            'custom' => "Custom ({$days}d)",
            default => ucfirst($planLower),
        };

        $payload = [
            'v' => 1,
            'app_name' => (string)($options['app_name'] ?? LICENSE_APP_NAME),
            'product' => strtoupper(trim((string)($options['product'] ?? LICENSE_PRODUCT_CODE))),
            'client' => trim($clientName) ?: 'Valued Client',
            'system_key' => strtoupper(trim($systemKey)),
            'mac' => strtoupper(trim((string)($options['mac'] ?? ''))),
            'ip' => trim((string)($options['ip'] ?? '')),
            'plan' => $planLower,
            'plan_label' => $planLabel,
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
        ];

        $payloadB64 = self::b64uEncode((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
        $sig = '';
        if (!openssl_sign($payloadB64, $sig, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('OpenSSL signing failed.');
        }
        $licenseKey = 'ULK1.' . $payloadB64 . '.' . self::b64uEncode($sig);

        // Append to local developer ledger
        $ledgerDir = dirname(LICENSE_LEDGER_PATH);
        if (!is_dir($ledgerDir)) {
            @mkdir($ledgerDir, 0755, true);
        }
        $ledger = [];
        if (is_file(LICENSE_LEDGER_PATH)) {
            $decoded = json_decode((string)@file_get_contents(LICENSE_LEDGER_PATH), true);
            if (is_array($decoded)) $ledger = $decoded;
        }
        array_unshift($ledger, [
            'client' => $payload['client'],
            'app_name' => $payload['app_name'],
            'product' => $payload['product'],
            'system_key' => $payload['system_key'],
            'plan_label' => $planLabel,
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
        ]);
        @file_put_contents(LICENSE_LEDGER_PATH, json_encode(array_slice($ledger, 0, 100), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $licenseKey;
    }

    public static function inspectLicense(string $licenseKey): array
    {
        $licenseKey = trim($licenseKey);
        $parts = explode('.', $licenseKey);
        if (count($parts) !== 3) {
            return ['valid' => false, 'error' => 'Malformed license key format.'];
        }

        [$prefix, $payloadB64, $sigB64] = $parts;
        $payloadJson = self::b64uDecode($payloadB64);
        $sigRaw = self::b64uDecode($sigB64);
        if ($payloadJson === false || $sigRaw === false) {
            return ['valid' => false, 'error' => 'Invalid base64 encoding in license key.'];
        }

        $payload = json_decode($payloadJson, true);
        if (!is_array($payload)) {
            return ['valid' => false, 'error' => 'Corrupted license payload.'];
        }

        if ($prefix === 'ULK1') {
            $pubKey = openssl_pkey_get_public(LICENSE_PUBLIC_KEY_PEM);
            if (!$pubKey) {
                return ['valid' => false, 'error' => 'Public verification key is invalid.'];
            }
            $ok = openssl_verify($payloadB64, $sigRaw, $pubKey, OPENSSL_ALGO_SHA256);
            if ($ok !== 1) {
                return ['valid' => false, 'error' => 'ECDSA signature verification failed (forged or tampered key).'];
            }
        } elseif ($prefix === 'TOFU1') {
            $expected = hash_hmac('sha256', $payloadB64, self::tofuSecret(), true);
            if (!hash_equals($expected, $sigRaw)) {
                return ['valid' => false, 'error' => 'Auto-bound license signature invalid.'];
            }
        } else {
            return ['valid' => false, 'error' => 'Unsupported license version prefix.'];
        }

        $expiresAt = (string)($payload['expires_at'] ?? '');
        $isLifetime = (strtoupper($expiresAt) === 'LIFETIME');
        $isExpired = false;
        $daysRemaining = 0;
        if (!$isLifetime && $expiresAt !== '') {
            $expTs = strtotime($expiresAt . ' 23:59:59');
            $isExpired = ($expTs !== false && time() > $expTs);
            if ($expTs !== false && !$isExpired) {
                $daysRemaining = max(0, (int)ceil(($expTs - time()) / 86400));
            }
        }

        return [
            'valid' => true,
            'type' => $prefix,
            'app_name' => (string)($payload['app_name'] ?? LICENSE_APP_NAME),
            'product' => (string)($payload['product'] ?? ''),
            'client' => (string)($payload['client'] ?? ''),
            'system_key' => (string)($payload['system_key'] ?? ''),
            'mac' => (string)($payload['mac'] ?? ''),
            'ip' => (string)($payload['ip'] ?? ''),
            'plan' => (string)($payload['plan'] ?? ''),
            'plan_label' => (string)($payload['plan_label'] ?? ''),
            'issued_at' => (string)($payload['issued_at'] ?? ''),
            'expires_at' => $expiresAt,
            'is_lifetime' => $isLifetime,
            'is_expired' => $isExpired,
            'days_remaining' => $daysRemaining,
        ];
    }

    private static function getDbSafe(): ?PDO
    {
        if (!function_exists('get_db')) return null;
        try {
            return get_db();
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function readDbSetting(string $key): ?string
    {
        $db = self::getDbSafe();
        if (!$db) return null;
        try {
            $st = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1");
            $st->execute([$key]);
            $val = $st->fetchColumn();
            return $val !== false ? (string)$val : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function writeDbSetting(string $key, string $value): void
    {
        $db = self::getDbSafe();
        if (!$db) return;
        try {
            $st = $db->prepare("INSERT INTO system_settings (setting_key, setting_value, setting_group) VALUES (?, ?, 'License') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $st->execute([$key, $value]);
        } catch (Throwable $e) {
            // Ignore
        }
    }

    private static function isTofuAlreadyConsumed(): bool
    {
        if (self::readDbSetting('license_tofu_bound') === '1') {
            return true;
        }
        $db = self::getDbSafe();
        if ($db) {
            try {
                $mig = $db->query("SELECT 1 FROM system_migrations WHERE migration_name = 'tofu_hardware_license_v1' LIMIT 1")->fetchColumn();
                if ($mig) return true;
            } catch (Throwable $e) {
                // Table may not exist on older DBs
            }
        }
        return false;
    }

    private static function tryOneTimeAutoBind(): ?string
    {
        if (is_file(LICENSE_STORAGE_PATH)) {
            return null;
        }
        if (self::isTofuAlreadyConsumed()) {
            return null;
        }
        $existingDbKey = trim((string)(self::readDbSetting('system_license_key') ?? ''));
        if ($existingDbKey !== '') {
            return null;
        }

        $hw = self::getHardwareInfo();
        $payload = [
            'v' => 1,
            'app_name' => LICENSE_APP_NAME,
            'product' => strtoupper(LICENSE_PRODUCT_CODE),
            'client' => self::readDbSetting('company_name') ?: 'Licensed Installation',
            'system_key' => $hw['system_key'],
            'mac' => '',
            'ip' => '',
            'plan' => 'lifetime',
            'plan_label' => 'Lifetime (Auto-Bound)',
            'issued_at' => date('Y-m-d'),
            'expires_at' => 'LIFETIME',
        ];
        $payloadB64 = self::b64uEncode((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
        $hmac = hash_hmac('sha256', $payloadB64, self::tofuSecret(), true);
        $token = 'TOFU1.' . $payloadB64 . '.' . self::b64uEncode($hmac);

        $dir = dirname(LICENSE_STORAGE_PATH);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents(LICENSE_STORAGE_PATH, $token . "\n");
        self::writeDbSetting('system_license_key', $token);
        self::writeDbSetting('license_tofu_bound', '1');

        $db = self::getDbSafe();
        if ($db) {
            try {
                $db->exec("CREATE TABLE IF NOT EXISTS system_migrations (id INT AUTO_INCREMENT PRIMARY KEY, migration_name VARCHAR(120) NOT NULL UNIQUE, executed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)");
                $db->prepare("INSERT IGNORE INTO system_migrations (migration_name) VALUES ('tofu_hardware_license_v1')")->execute();
            } catch (Throwable $e) {
                // Ignore
            }
        }

        return $token;
    }

    public static function verifyKeyAgainstCurrentMachine(string $licenseKey): array
    {
        $info = self::inspectLicense($licenseKey);
        if (!$info['valid']) {
            return $info;
        }

        $expectedProd = strtoupper(trim(LICENSE_PRODUCT_CODE));
        $keyProd = strtoupper(trim($info['product']));
        if ($keyProd !== '*' && $keyProd !== $expectedProd) {
            return ['valid' => false, 'error' => "License is for another product ({$keyProd}), not {$expectedProd}.", 'details' => $info];
        }

        if (!empty($info['is_expired'])) {
            return ['valid' => false, 'error' => "License expired on {$info['expires_at']}.", 'details' => $info];
        }

        $hw = self::getHardwareInfo();
        if (self::normalizeSystemKey($info['system_key']) !== self::normalizeSystemKey($hw['system_key'])) {
            return [
                'valid' => false,
                'error' => "Hardware mismatch: this license is locked to {$info['system_key']}, but current machine is {$hw['system_key']}.",
                'details' => $info,
            ];
        }

        if ($info['mac'] !== '' && !in_array(strtoupper($info['mac']), $hw['macs'], true)) {
            return ['valid' => false, 'error' => "MAC address lock mismatch ({$info['mac']}).", 'details' => $info];
        }

        if ($info['ip'] !== '') {
            $ipPattern = str_replace(['.', '*'], ['\.', '.*'], $info['ip']);
            $ipMatched = false;
            foreach ($hw['server_ips'] as $liveIp) {
                if (preg_match('/^' . $ipPattern . '$/i', $liveIp)) {
                    $ipMatched = true;
                    break;
                }
            }
            if (!$ipMatched && strcasecmp($info['ip'], $hw['hostname']) !== 0) {
                return ['valid' => false, 'error' => "IP / Host lock mismatch ({$info['ip']}).", 'details' => $info];
            }
        }

        return $info;
    }

    public static function verifyStoredLicense(): array
    {
        $fileKey = is_file(LICENSE_STORAGE_PATH) ? trim((string)@file_get_contents(LICENSE_STORAGE_PATH)) : '';
        $dbKey = trim((string)(self::readDbSetting('system_license_key') ?? ''));
        $key = $fileKey !== '' ? $fileKey : $dbKey;

        if ($key === '') {
            $autoKey = self::tryOneTimeAutoBind();
            if ($autoKey !== null) {
                $key = $autoKey;
            }
        }

        if ($key === '') {
            return ['valid' => false, 'error' => 'No active license found for this installation.'];
        }

        $res = self::verifyKeyAgainstCurrentMachine($key);
        if (!empty($res['valid'])) {
            // Keep file and DB mirrored on valid machine
            if ($fileKey === '') {
                $dir = dirname(LICENSE_STORAGE_PATH);
                if (!is_dir($dir)) @mkdir($dir, 0755, true);
                @file_put_contents(LICENSE_STORAGE_PATH, $key . "\n");
            }
            if ($dbKey === '') {
                self::writeDbSetting('system_license_key', $key);
                self::writeDbSetting('license_tofu_bound', '1');
            }
        }
        return $res;
    }

    public static function activate(string $licenseKey): array
    {
        $licenseKey = trim($licenseKey);
        if ($licenseKey === '') {
            return ['valid' => false, 'error' => 'Please enter a license key.'];
        }
        $inspect = self::inspectLicense($licenseKey);
        if (empty($inspect['valid']) || ($inspect['type'] ?? '') !== 'ULK1') {
            return ['valid' => false, 'error' => $inspect['error'] ?? 'Only official ULK1 keys from Master Keygen can activate this installation.'];
        }

        $res = self::verifyKeyAgainstCurrentMachine($licenseKey);
        if (empty($res['valid'])) {
            return $res;
        }

        $dir = dirname(LICENSE_STORAGE_PATH);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents(LICENSE_STORAGE_PATH, $licenseKey . "\n");
        self::writeDbSetting('system_license_key', $licenseKey);
        self::writeDbSetting('license_tofu_bound', '1');
        return $res;
    }

    public static function enforce(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $script = strtolower(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')));
        if (in_array($script, ['activate.php', 'keygen.php'], true)) {
            return;
        }

        $status = self::verifyStoredLicense();
        if (!empty($status['valid'])) {
            return;
        }

        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || str_contains(strtolower((string)($_SERVER['SCRIPT_NAME'] ?? '')), 'ajax');

        if ($isAjax) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'license_blocked' => true,
                'system_key' => self::getSystemKey(),
                'error' => $status['error'] ?? 'License verification failed.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $activateUrl = defined('BASE_URL') ? (BASE_URL . 'activate.php') : 'activate.php';
        header('Location: ' . $activateUrl);
        exit;
    }
}
