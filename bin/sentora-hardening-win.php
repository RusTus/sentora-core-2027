<?php

/**
 * The hardening check on Windows (Server Monitor's Hardening card): what bin/sentora-post-install-check --json is on Linux,
 * with Windows' own checks. Run as SYSTEM by the daemon (hourly, and when the card's "Run the check now" asks); it only
 * reads, and writes the report where the card reads it (the state folder's monitor\hardening.json and its history of 90).
 *
 * Every line: ok, warn or fail, its area and what to do. The score: OK 1 point, a warning half, a failure none, of 100.
 *
 * @package Sentora
 * @license GPL-3.0 https://www.gnu.org/licenses/gpl-3.0.html
 *
 * Written by RusTus, 2026-12-05
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
set_time_limit(600);
chdir(str_replace('/bin', '/', str_replace('\\', '/', __DIR__)));
require_once 'dryden/loader.inc.php';
require_once 'cnf/db.php';
require_once 'inc/dbc.inc.php';
if (!sys_versions::IsWindows()) {
    fwrite(STDERR, "Windows only (Linux: sentora-post-install-check --json).\n");
    exit(1);
}
const HW_DIR = '/var/lib/sentora/monitor/';

$lock = @fopen(sys_get_temp_dir() . '\\sentora-hardening.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}
// (the card's request is taken at once: a check that fails does not start again every daemon run, only hourly)
@unlink('/var/lib/sentora/tmp/hardening-request');

// --- what Windows says, in one PowerShell run (read only)
$ps = <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$f = [ordered]@{}
$f.fw = @(Get-NetFirewallProfile | ForEach-Object { @{ name = "$($_.Name)"; on = [bool]($_.Enabled -eq 'True' -or $_.Enabled -eq 1); inbound = "$($_.DefaultInboundAction)" } })
$ts = Get-ItemProperty 'HKLM:\System\CurrentControlSet\Control\Terminal Server'
$rdp = Get-ItemProperty 'HKLM:\System\CurrentControlSet\Control\Terminal Server\WinStations\RDP-Tcp'
$f.rdp = @{ on = ($ts.fDenyTSConnections -eq 0); nla = ($rdp.UserAuthentication -eq 1); port = [int]$rdp.PortNumber }
$f.smb1 = [bool](Get-SmbServerConfiguration).EnableSMB1Protocol
$mp = Get-MpComputerStatus
$f.defender = @{ there = [bool]$mp; on = [bool]$mp.AMServiceEnabled; realtime = [bool]$mp.RealTimeProtectionEnabled; sigAge = [int]$mp.AntivirusSignatureAge }
$hf = Get-HotFix | Where-Object { $_.InstalledOn } | Sort-Object InstalledOn -Descending | Select-Object -First 1
$f.lastUpdateDays = if ($hf) { [int]((Get-Date) - $hf.InstalledOn).TotalDays } else { -1 }
$f.reboot = (Test-Path 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired') -or (Test-Path 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Component Based Servicing\RebootPending')
$g = Get-LocalUser | Where-Object { $_.SID -like 'S-1-5-*-501' } | Select-Object -First 1
$f.guest = [bool]($g -and $g.Enabled)
$a = Get-LocalUser | Where-Object { $_.SID -like 'S-1-5-*-500' } | Select-Object -First 1
$f.admin = @{ on = [bool]($a -and $a.Enabled); name = "$($a.Name)" }
$cfg = Join-Path $env:TEMP ('sentora-secpol-' + [guid]::NewGuid().ToString('N') + '.inf')
$null = secedit /export /cfg $cfg /areas SECURITYPOLICY /quiet
$sp = @{}
foreach ($l in (Get-Content $cfg -ErrorAction SilentlyContinue)) { if ($l -match '^\s*(MinimumPasswordLength|LockoutBadCount|PasswordComplexity|MaximumPasswordAge)\s*=\s*(-?\d+)') { $sp[$Matches[1]] = [int]$Matches[2] } }
Remove-Item $cfg -Force -ErrorAction SilentlyContinue
$f.policy = $sp
$f.uac = ((Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System').EnableLUA -eq 1)
$f.time = @{ type = "$((Get-ItemProperty 'HKLM:\SYSTEM\CurrentControlSet\Services\W32Time\Parameters').Type)"; running = ((Get-Service W32Time).Status -eq 'Running') }
$names = @{}
Get-Process | ForEach-Object { $names[$_.Id] = $_.ProcessName }
$f.listen = @(Get-NetTCPConnection -State Listen | ForEach-Object { @{ ip = "$($_.LocalAddress)"; port = [int]$_.LocalPort; prog = "$($names[[int]$_.OwningProcess])" } })
$f.bitlocker = "$((Get-BitLockerVolume -MountPoint $env:SystemDrive).ProtectionStatus)"
$f | ConvertTo-Json -Depth 5 -Compress
PS;
$enc = base64_encode(mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8'));
$raw = array();
exec('powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand ' . $enc . ' 2>NUL', $raw);
$f = json_decode(trim(implode('', $raw)), true);
$f = is_array($f) ? $f : array();

$rows = array();
$cur = '';
$add = function ($status, $text) use (&$rows, &$cur) {
    $rows[] = array('status' => $status, 'section' => $cur, 'text' => $text);
};
$opt = function ($n) {
    return (string) ctrl_options::GetSystemOption($n);
};

// --- the firewall
$cur = 'Windows Firewall';
if (!isset($f['fw']) || !$f['fw']) {
    $add('warn', 'its state could not be read');
}
foreach ((array) ($f['fw'] ?? array()) as $p) {
    $n = (string) $p['name'];
    if (empty($p['on'])) {
        $add('fail', 'the ' . $n . ' profile is switched off: Set-NetFirewallProfile -Profile ' . $n . ' -Enabled True');
    } elseif (strcasecmp((string) $p['inbound'], 'Allow') === 0) {
        $add('fail', 'the ' . $n . ' profile lets every connection in: Set-NetFirewallProfile -Profile ' . $n . ' -DefaultInboundAction Block');
    } else {
        $add('ok', 'the ' . $n . ' profile is on and lets in only what its rules allow');
    }
}

// --- what listens for the world, and what must stay on this server only
$cur = 'Listening ports (only this server may reach the inside services)';
$listen = (array) ($f['listen'] ?? array());
$local = function ($ip) {
    return in_array($ip, array('127.0.0.1', '::1'), true);
};
$inside = array(
    'MySQL (3306)' => array('mysqld', array(3306, 33060)),
    'the mail server\'s admin API (8443)' => array('stalwart', array(8443)),
    'ClamAV (3310)' => array('clamd', array(3310)),
);
foreach ($inside as $label => $w) {
    $open = array();
    $seen = false;
    foreach ($listen as $l) {
        if (strcasecmp((string) $l['prog'], $w[0]) === 0 && in_array((int) $l['port'], $w[1], true)) {
            $seen = true;
            if (!$local((string) $l['ip'])) {
                $open[] = $l['ip'] . ':' . $l['port'];
            }
        }
    }
    if ($seen) {
        $add($open ? 'fail' : 'ok', $open ? $label . ' listens for the network (' . implode(', ', $open) . '): it must listen on 127.0.0.1 only' : $label . ' listens on this server only');
    }
}
$cgi = array();
foreach ($listen as $l) {
    if (strcasecmp((string) $l['prog'], 'php-cgi') === 0 && !$local((string) $l['ip'])) {
        $cgi[] = $l['ip'] . ':' . $l['port'];
    }
}
$add($cgi ? 'fail' : 'ok', $cgi ? 'a hosting account\'s PHP listens for the network (' . implode(', ', array_slice($cgi, 0, 4)) . '): run the installer again to repair it' : 'the hosting accounts\' PHP listens on this server only');

// --- remote desktop, file sharing
$cur = 'Remote access and file sharing';
if (!empty($f['rdp']['on'])) {
    $add(!empty($f['rdp']['nla']) ? 'ok' : 'fail', !empty($f['rdp']['nla']) ? 'Remote Desktop asks who you are before it opens a session (Network Level Authentication)'
        : 'Remote Desktop opens a session before it knows who you are: switch Network Level Authentication on (System Properties, Remote)');
    if ((int) ($f['rdp']['port'] ?? 3389) === 3389) {
        $add('warn', 'Remote Desktop is on its usual port 3389, open to the world unless the firewall limits it: allow it from your own addresses only (Windows Firewall, the Remote Desktop rules\' Scope)');
    }
} else {
    $add('ok', 'Remote Desktop is off');
}
if (isset($f['smb1'])) {
    $add(!empty($f['smb1']) ? 'fail' : 'ok', !empty($f['smb1']) ? 'the old file-sharing protocol SMBv1 is on: Set-SmbServerConfiguration -EnableSMB1Protocol $false' : 'the old file-sharing protocol SMBv1 is off');
}

// --- accounts and passwords
$cur = 'Accounts and passwords';
$add(!empty($f['guest']) ? 'fail' : 'ok', !empty($f['guest']) ? 'the Guest account is on: Disable-LocalUser -SID (Get-LocalUser Guest).SID' : 'the Guest account is off');
if (!empty($f['admin']['on']) && strcasecmp((string) $f['admin']['name'], 'Administrator') === 0) {
    $add('warn', 'the built-in Administrator account keeps its well-known name, the first one guessed: rename it, or use another administrator and switch it off');
} else {
    $add('ok', 'the built-in Administrator account is renamed or off');
}
$pol = (array) ($f['policy'] ?? array());
if (isset($pol['MinimumPasswordLength'])) {
    $len = (int) $pol['MinimumPasswordLength'];
    $add($len >= 12 ? 'ok' : ($len >= 8 ? 'warn' : 'fail'), $len >= 12 ? 'passwords are at least ' . $len . ' characters' : 'passwords may be ' . $len . ' characters: ask for 12 or more (net accounts /minpwlen:12)');
}
if (isset($pol['LockoutBadCount'])) {
    $n = (int) $pol['LockoutBadCount'];
    $add($n > 0 && $n <= 10 ? 'ok' : 'warn', $n > 0 && $n <= 10 ? 'an account is locked after ' . $n . ' wrong passwords' : 'wrong passwords never lock an account: net accounts /lockoutthreshold:10');
}
if (isset($f['uac'])) {
    $add(!empty($f['uac']) ? 'ok' : 'fail', !empty($f['uac']) ? 'User Account Control is on' : 'User Account Control is off: every program an administrator starts has full rights');
}

// --- updates, antivirus, time
$cur = 'Updates, antivirus and time';
$d = (int) ($f['lastUpdateDays'] ?? -1);
if ($d >= 0) {
    $add($d <= 35 ? 'ok' : ($d <= 60 ? 'warn' : 'fail'), $d <= 35 ? 'Windows Update installed an update ' . $d . ' day(s) ago' : 'the last Windows update is ' . $d . ' days old: run Windows Update');
}
if (!empty($f['reboot'])) {
    $add('warn', 'updates wait for a restart: restart the server at a quiet time');
}
if (!empty($f['defender']['there'])) {
    if (empty($f['defender']['on']) || empty($f['defender']['realtime'])) {
        $add('fail', 'Microsoft Defender\'s real-time protection is off');
    } else {
        $age = (int) $f['defender']['sigAge'];
        $add($age <= 3 ? 'ok' : 'warn', $age <= 3 ? 'Microsoft Defender protects in real time, its signatures ' . $age . ' day(s) old' : 'Microsoft Defender\'s signatures are ' . $age . ' days old: Update-MpSignature');
    }
} else {
    $add('warn', 'Microsoft Defender does not answer (another antivirus may be in its place)');
}
if (isset($f['time']['type'])) {
    $sync = !empty($f['time']['running']) && strcasecmp((string) $f['time']['type'], 'NoSync') !== 0;
    $add($sync ? 'ok' : 'warn', $sync ? 'the clock is kept right (Windows Time, ' . $f['time']['type'] . ')' : 'the clock is not kept right: certificates and sign-in codes need it (Start-Service W32Time; w32tm /resync)');
}

// --- the web server's TLS, and the panel's own address
$cur = 'TLS and the panel';
$tls = '';
foreach (array($opt('apache_vhost'), dirname(dirname($opt('apache_vhost'))) . '/apache/httpd.conf') as $cf) {
    $t = is_file($cf) ? (string) @file_get_contents($cf) : '';
    if (preg_match('/^\s*SSLProtocol\s+(.+)$/mi', $t, $m)) {
        $tls = trim($m[1]);
        break;
    }
}
if ($tls === '') {
    foreach ((array) glob(rtrim(str_replace('\\', '/', dirname(dirname($opt('apache_vhost')))), '/') . '/apache/*.conf') as $cf) {
        if (preg_match('/^\s*SSLProtocol\s+(.+)$/mi', (string) @file_get_contents($cf), $m)) {
            $tls = trim($m[1]);
            break;
        }
    }
}
if ($tls !== '') {
    $old = preg_match('/\+?(SSLv3|TLSv1(\.1)?)(\s|$)/i', preg_replace('/-\S+/', '', $tls)) || stripos($tls, 'all') !== false && stripos($tls, '-all') === false;
    $add($old ? 'fail' : 'ok', $old ? 'Apache still speaks old TLS (' . $tls . '): SSLProtocol -all +TLSv1.2 +TLSv1.3' : 'Apache speaks TLS 1.2 and 1.3 only');
}
$add($opt('panel_ssl_tx') !== '' ? 'ok' : 'warn', $opt('panel_ssl_tx') !== '' ? 'the panel has its own certificate (Sencrypt)' : 'the panel uses the installer\'s own certificate: give it one on the Sencrypt page');
$acl = array();
exec('icacls.exe "' . str_replace('/', '\\', dirname(dirname(rtrim($opt('apache_vhost'), '/\\')))) . '" 2>NUL', $acl);
$wide = preg_grep('/(BUILTIN\\\\Users|Everyone|S-1-1-0|S-1-5-32-545):/i', $acl);
$add($wide ? 'fail' : 'ok', $wide ? 'the settings folder (passwords, keys) can be read by every user: run the installer again to repair its rights' : 'the settings folder (passwords, keys) is for administrators and SYSTEM only');
// Web Hardening keeps ModSecurity's mode in its own table (x_ph_settings, ms:mode: off, watch or on)
$waf = null;
try {
    $q = $zdbh->prepare("SELECT ph_value_tx FROM x_ph_settings WHERE ph_name_vc = 'ms:mode'");
    $q->execute();
    $waf = (string) $q->fetchColumn();
} catch (Exception $e) {
    $waf = null;
}
if ($waf !== null) {
    $add($waf === 'on' ? 'ok' : 'warn', $waf === 'on' ? 'ModSecurity stops attacks on the websites (Web Hardening)' : ($waf === 'watch' ? 'ModSecurity only watches (Web Hardening): switch it on once its log shows no false alarms' : 'ModSecurity is switched off: switch it on in Web Hardening'));
} else {
    $add('warn', 'no web application firewall: add Web Hardening from Repo Browser (ModSecurity)');
}

// --- backups
$cur = 'Backups';
$ob = json_decode((string) @file_get_contents('/var/lib/sentora/offsite-backup.json'), true);
if ($opt('offsite_enabled') === 'true') {
    $last = is_array($ob) ? (int) ($ob['last_ok'] ?? 0) : 0;
    $add($last > time() - 2 * 86400 ? 'ok' : 'fail', $last > time() - 2 * 86400 ? 'the off-server backup made a good copy ' . date('Y-m-d H:i', $last) : 'the off-server backup has made no good copy in 2 days: see Backup Config');
} else {
    $add('warn', 'no off-server backup: switch it on in Backup Config (another disk or a network share)');
}
if (isset($f['bitlocker'])) {
    $add($f['bitlocker'] === 'On' ? 'ok' : 'warn', $f['bitlocker'] === 'On' ? 'the system disk is encrypted (BitLocker)' : 'the system disk is not encrypted (BitLocker): a stolen disk or copy of it can be read');
}

// --- the report and its history, written whole and then put in place
$n = array('ok' => 0, 'warn' => 0, 'fail' => 0);
foreach ($rows as $r) {
    $n[$r['status']]++;
}
$t = array_sum($n);
$report = array('time' => time(), 'score' => $t ? (int) round(100 * ($n['ok'] + $n['warn'] / 2) / $t) : 0, 'ok' => $n['ok'], 'warn' => $n['warn'], 'fail' => $n['fail'], 'checks' => $rows, 'windows' => true);
if (!is_dir(HW_DIR)) {
    @mkdir(HW_DIR, 0750, true);
}
$put = function ($file, $data) {
    if (@file_put_contents($file . '.new', json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        @unlink($file);
        @rename($file . '.new', $file);
    }
};
$put(HW_DIR . 'hardening.json', $report);
$h = json_decode((string) @file_get_contents(HW_DIR . 'hardening-history.json'), true);
$h = is_array($h) ? $h : array();
$h[] = array('time' => $report['time'], 'score' => $report['score'], 'ok' => $n['ok'], 'warn' => $n['warn'], 'fail' => $n['fail']);
$put(HW_DIR . 'hardening-history.json', array_slice($h, -90));
echo 'hardening check: ' . $report['score'] . ' / 100 (' . $n['ok'] . ' OK, ' . $n['warn'] . ' WARN, ' . $n['fail'] . " FAIL)\n";
flock($lock, LOCK_UN);
fclose($lock);
