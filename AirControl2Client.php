<?php
/**
 * AirControl2 API Client Library
 * 
 * Shared helper for authenticating and querying the Ubiquiti AirControl2 REST API.
 * Used by: is-radio-up, radio-ticket, splynx-ip-audit, airos-to-dhcp
 * 
 * Usage:
 *   require_once __DIR__ . '/../aircontrol2-helpers/AirControl2Client.php';
 *   $ac2 = new AirControl2Client();  // reads creds from shared file
 *   $ac2->login();
 *   $device = $ac2->findDeviceByIp('192.168.1.1');
 *   $ac2->logout();
 */

class AirControl2Client {
    private string $baseUrl;
    private string $host;
    private string $port;
    private string $proto;
    private string $login;
    private string $pass;
    private ?string $cookieFile = null;
    private string $csrfToken = '';
    private bool $loggedIn = false;

    // Default creds file path (shared with airos-to-dhcp)
    const DEFAULT_CREDS_FILE = '/var/www/.config/airos-to-dhcp/aircontrol_creds';

    /**
     * @param string|null $credsFile  Path to credentials file, or null for default
     * @param array|null  $creds      Direct credentials ['host','port','proto','login','pass']
     */
    public function __construct(?string $credsFile = null, ?array $creds = null) {
        if ($creds) {
            $this->host = $creds['host'] ?? '';
            $this->port = $creds['port'] ?? '9082';
            $this->proto = $creds['proto'] ?? 'https';
            $this->login = $creds['login'] ?? '';
            $this->pass = $creds['pass'] ?? '';
        } else {
            $file = $credsFile ?? self::DEFAULT_CREDS_FILE;
            $this->loadCredsFromFile($file);
        }

        $this->baseUrl = "{$this->proto}://{$this->host}:{$this->port}/api/v1";
    }

    public function __destruct() {
        $this->cleanup();
    }

    /**
     * Check if credentials are configured.
     */
    public function isConfigured(): bool {
        return !empty($this->host) && !empty($this->login);
    }

    /**
     * Get the base URL for reference.
     */
    public function getBaseUrl(): string {
        return $this->baseUrl;
    }

    /**
     * Login to AirControl2. Returns true on success.
     */
    public function login(): bool {
        if (!$this->isConfigured()) return false;

        $this->cookieFile = tempnam(sys_get_temp_dir(), 'ac2_');

        $ch = curl_init("{$this->baseUrl}/login");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['username' => $this->login, 'password' => $this->pass]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TIMEOUT => 10,
        ]);
        $body = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200) {
            $this->loggedIn = true;
            // Extract CSRF token if present
            if ($body) {
                $data = json_decode($body, true);
                $this->csrfToken = $data['csrfToken'] ?? '';
            }
            return true;
        }

        return false;
    }

    /**
     * Fetch all devices. Returns the raw device list array.
     */
    public function fetchAllDevices(): array {
        if (!$this->loggedIn) return [];

        $ch = curl_init("{$this->baseUrl}/devices");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TIMEOUT => 120,
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);

        if (!$resp) return [];
        $data = json_decode($resp, true);
        return $data['results'] ?? $data ?? [];
    }

    /**
     * Find a device by its IP address.
     * AC2 stores IP as a long integer in properties.ip
     * 
     * @return array|null  Device data or null if not found
     */
    public function findDeviceByIp(string $ip): ?array {
        $devices = $this->fetchAllDevices();
        $targetLong = ip2long($ip);

        foreach ($devices as $dev) {
            $props = $dev['properties'] ?? [];
            $devIp = $props['ip'] ?? null;
            if ($devIp !== null && (int)$devIp === $targetLong) {
                return $dev;
            }
        }

        return null;
    }

    /**
     * Find a device by MAC address.
     * 
     * @return array|null  Device data or null if not found
     */
    public function findDeviceByMac(string $mac): ?array {
        $mac = strtoupper(str_replace('-', ':', $mac));

        // Try direct API endpoint first
        $ch = curl_init("{$this->baseUrl}/devices/mac/{$mac}");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TIMEOUT => 10,
        ]);
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200 && $resp) {
            $data = json_decode($resp, true);
            if ($data && !isset($data['error'])) {
                return $data;
            }
        }

        return null;
    }

    /**
     * Get all devices indexed by IP address.
     * Returns [ip_string => device_data]
     */
    public function getAllDevicesByIp(): array {
        $devices = $this->fetchAllDevices();
        $byIp = [];

        foreach ($devices as $dev) {
            $props = $dev['properties'] ?? [];
            $ipLong = $props['ip'] ?? null;
            if ($ipLong !== null && (int)$ipLong !== 0) {
                $ipStr = long2ip((int)$ipLong);
                $byIp[$ipStr] = $dev;
            }
        }

        return $byIp;
    }

    /**
     * Update device basic properties (e.g. description, tag).
     */
    public function updateDeviceProperties(int $deviceId, array $properties): bool {
        if (!$this->loggedIn) return false;

        $payload = [array_merge(['deviceId' => $deviceId], $properties)];

        $ch = curl_init("{$this->baseUrl}/devices/basic-properties");
        $headers = ['Content-Type: application/json'];
        if ($this->csrfToken) {
            $headers[] = "X-Csrf-Token: {$this->csrfToken}";
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'PATCH',
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TIMEOUT => 10,
        ]);
        curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ($httpCode === 200 || $httpCode === 204);
    }

    /**
     * Extract common device info into a simplified array.
     */
    public static function extractDeviceInfo(array $device): array {
        $props = $device['properties'] ?? [];
        $status = $device['status'] ?? [];
        $summary = $device['summary'] ?? [];

        return [
            'device_id'      => $device['id'] ?? null,
            'device_name'    => $props['hostname'] ?? $summary['deviceNodeName'] ?? '',
            'model'          => $summary['subsystemId'] ?? '',
            'mac'            => $props['mac'] ?? '',
            'online'         => !empty($status['online']),
            'last_seen'      => $device['lastHeartbeat'] ?? null,
            'signal'         => $props['signal@ath0~current'] ?? $props['signal@ath0~5min'] ?? null,
            'noise'          => $props['noise@ath0~current'] ?? null,
            'tx_rate'        => $props['txRate@ath0~current'] ?? null,
            'rx_rate'        => $props['rxRate@ath0~current'] ?? null,
            'tx_throughput'  => $props['txTroughput@ath0~current'] ?? null,
            'rx_throughput'  => $props['rxTroughput@ath0~current'] ?? null,
            'lan_speed'      => $props['lanSpeed'] ?? null,
            'eth_status'     => $props['ifStatus@eth0'] ?? null,
            'uptime'         => $props['uptime'] ?? null,
            'firmware'       => $device['firmwareVersion']['full'] ?? '',
            'air_time'       => $props['airTime~current'] ?? null,
            'channel_width'  => $props['channelWidth'] ?? null,
            'frequency'      => $props['freq@ath0'] ?? null,
            'ssid'           => $props['essid'] ?? null,
            'ssh_port'       => $props['sshPort'] ?? null,
            'web_port'       => $props['webUiPort'] ?? null,
            'description'    => $props['description'] ?? '',
            'ip'             => isset($props['ip']) ? long2ip((int)$props['ip']) : null,
        ];
    }

    /**
     * Cleanup cookie file.
     */
    public function cleanup(): void {
        if ($this->cookieFile && file_exists($this->cookieFile)) {
            @unlink($this->cookieFile);
        }
        $this->loggedIn = false;
    }

    /**
     * Alias for cleanup.
     */
    public function logout(): void {
        $this->cleanup();
    }

    // --- Private ---

    private function loadCredsFromFile(string $file): void {
        $this->host = '';
        $this->port = '9082';
        $this->proto = 'https';
        $this->login = '';
        $this->pass = '';

        if (!file_exists($file)) return;
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (empty($lines)) return;

        $parts = preg_split('/\s+/', trim($lines[0]));
        if (count($parts) >= 3) {
            $this->host = $parts[0];
            $this->login = $parts[1];
            $this->pass = $parts[2];
            $this->port = $parts[3] ?? '9082';
            $this->proto = $parts[4] ?? 'https';
        }
    }
}
