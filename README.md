# AirControl2 Helpers

Shared PHP library for interacting with the Ubiquiti AirControl2 REST API.

## Usage

```php
require_once __DIR__ . '/../aircontrol2-helpers/AirControl2Client.php';

$ac2 = new AirControl2Client();  // reads creds from /var/www/.config/airos-to-dhcp/aircontrol_creds
// or: $ac2 = new AirControl2Client('/path/to/creds');
// or: $ac2 = new AirControl2Client(null, ['host'=>'...', 'port'=>'9082', ...]);

if ($ac2->login()) {
    // Find device by IP
    $device = $ac2->findDeviceByIp('192.168.1.1');
    
    // Find device by MAC
    $device = $ac2->findDeviceByMac('AA:BB:CC:DD:EE:FF');
    
    // Get all devices indexed by IP
    $allByIp = $ac2->getAllDevicesByIp();
    
    // Extract simplified info
    $info = AirControl2Client::extractDeviceInfo($device);
    
    // Update device description
    $ac2->updateDeviceProperties($info['device_id'], ['description' => '{DHCP} My Device']);
    
    $ac2->logout();
}
```

## Credentials

Reads from `/var/www/.config/airos-to-dhcp/aircontrol_creds` by default.
Format: `HOST LOGIN PASS PORT PROTO` (space-separated, one line per host).

## Used by

- `is-radio-up/` — device lookup during diagnostics
- `radio-ticket/` — RSSI lookup for ticket creation
- `splynx-ip-audit/` — cross-reference IPs against AC2
- `airos-to-dhcp/` — device tagging after DHCP conversion

## Methods

| Method | Description |
|--------|-------------|
| `login()` | Authenticate with AC2 |
| `fetchAllDevices()` | Get all devices (raw array) |
| `findDeviceByIp($ip)` | Find single device by IP |
| `findDeviceByMac($mac)` | Find single device by MAC |
| `getAllDevicesByIp()` | All devices keyed by IP string |
| `updateDeviceProperties($id, $props)` | Update device description/tag |
| `extractDeviceInfo($device)` | Simplify raw device into clean array |
| `logout()` | Cleanup session |
