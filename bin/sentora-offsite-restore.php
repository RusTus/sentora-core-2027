<?php

/**
 * Restore from the off-server backup on Windows (Admin > Backup Config > Restore): what bin/sentora-panel-restore is on
 * Linux, for the copies bin/sentora-offsite-backup.php makes. Run as SYSTEM by the daemon; it writes the files the page
 * reads (/var/lib/sentora/restore-catalog.json, /var/lib/sentora/panel-restore.json).
 *
 *   php sentora-offsite-restore.php --list                                   the nights in the backup folder
 *   php sentora-offsite-restore.php --account SERVER DATE USER [files] [databases] [exact] [mail]
 *   php sentora-offsite-restore.php --full SERVER DATE --yes                the whole panel (a new or rebuilt server)
 *
 * One account: its websites come from the folder's up-to-date copy (files\hostdata\USER: the Windows copy keeps one,
 * not one per night), its databases from the night chosen (the ones the account has in the panel now). What the account
 * has now is saved first, in C:\zpanel\data\before-restore (Administrators and SYSTEM only). Its mailboxes: the backup
 * keeps one up-to-date copy of Stalwart's whole store (files\mail), so that copy is opened by a second Stalwart in its
 * recovery mode (on 127.0.0.1 only, a port and password of this run's own; it takes no mail) and the messages the
 * account's mailboxes no longer have are put back through the mail server's API (sys_winmail::RestoreFrom). Nothing is
 * removed from a mailbox, so nothing needs saving first.
 *
 * The whole panel, as on Linux: every database (the panel's own first), the hosting accounts' MySQL users, the panel's
 * encryption key, Matomo's salt, the certificates; then a daemon run makes the accounts, websites, PHP and mailboxes,
 * every account's websites are copied back and the mailboxes' mail put back as above (the mail itself: calendars,
 * contacts and webmail filters stay in the backup's store). This server keeps its name, address and off-server backup
 * settings; every database and C:\zpanel\configs as they were are saved first in data\before-restore\full-<time>.
 *
 * @package Sentora
 * @license GPL-3.0 https://www.gnu.org/licenses/gpl-3.0.html
 *
 * Written by RusTus, 2026-11-26
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
set_time_limit(0);
chdir(str_replace('/bin', '/', str_replace('\\', '/', __DIR__)));
require_once 'dryden/loader.inc.php';
require_once 'cnf/db.php';
require_once 'inc/dbc.inc.php';
if (!sys_versions::IsWindows()) {
    fwrite(STDERR, "Windows only (Linux: bin/sentora-panel-restore).\n");
    exit(1);
}
const RS_STATE = '/var/lib/sentora/panel-restore.json';
const RS_CATALOG = '/var/lib/sentora/restore-catalog.json';
$mode = isset($argv[1]) ? $argv[1] : '';
if (!in_array($mode, array('--list', '--account', '--full', '--put-back'), true)) {
    fwrite(STDERR, "sentora-offsite-restore.php --list | --account SERVER DATE USER [files] [databases] [exact] [mail] | --full SERVER DATE --yes\n");
    exit(2);
}

/**
 * Merge values into the restore state the page reads.
 *
 * @param array<string, mixed> $v
 * @param bool $fresh Start from nothing.
 * @return void
 */
function rs_state($v, $fresh = false)
{
    $d = $fresh ? array() : json_decode((string) @file_get_contents(RS_STATE), true);
    $d = is_array($d) ? $d : array();
    foreach ($v as $k => $x) {
        $d[$k] = is_string($x) ? substr($x, 0, 400) : $x;
    }
    @file_put_contents(RS_STATE, json_encode($d));
}

/**
 * One line in the log (logs\panel\panel-restore.log).
 *
 * @param string $t
 * @return void
 */
function rs_say($t)
{
    $log = rtrim(str_replace('\\', '/', (string) ctrl_options::GetSystemOption('log_dir')), '/') . '/panel/panel-restore.log';
    @file_put_contents($log, date('Y-m-d H:i:s') . '  ' . $t . "\r\n", FILE_APPEND);
    echo $t, "\n";
}

/**
 * The mail of the given mailboxes put back from the backup's copy of Stalwart's store: the copy is opened by a Stalwart
 * of its own in recovery mode (127.0.0.1 only, a port and password of this run's own; it takes no mail), and the
 * messages the mailboxes no longer have are put back through the mail server's API. Nothing is removed.
 *
 * @param string $src The backup's files\mail.
 * @param string[] $addrs
 * @param string $root C:\zpanel
 * @return array{0: int, 1: string[]} Messages put back; problems.
 */
function rs_mail($src, $addrs, $root)
{
    $addrs = array_values(array_filter($addrs, function ($a) { return (bool) preg_match('/^[^@\s"]{1,64}@[A-Za-z0-9.-]{1,253}$/', (string) $a); }));
    $exe = str_replace('/', '\\', (string) ctrl_options::GetSystemOption('mail_exe'));
    $exe = $exe !== '' ? $exe : $root . '\\bin\\stalwart\\stalwart.exe';
    $admin = sys_winmail::Admin();
    if (!is_file($exe) || $admin === null) {
        return array(0, array('the mail server is not installed here, so the mailboxes were not restored'));
    }
    $problems = array();
    $n = 0;
    // the copy of the store, beside the live one (Administrators and SYSTEM only), opened by a Stalwart of its own
    $tmp = $root . '\\data\\restore-mail';
    $cfg = $root . '\\data\\restore-mail.json';
    $slog = rtrim(str_replace('/', '\\', (string) ctrl_options::GetSystemOption('log_dir')), '\\') . '\\panel\\panel-restore-mail.log';
    $clean = function () use ($tmp, $cfg) {
        if (is_dir($tmp)) {
            exec('cmd.exe /c rmdir /s /q "' . $tmp . '"');
        }
        @unlink($cfg);
    };
    $clean();
    @mkdir($tmp, 0700, true);
    exec('icacls.exe "' . $tmp . '" /inheritance:r /grant:r *S-1-5-18:(OI)(CI)F *S-1-5-32-544:(OI)(CI)F 2>&1');
    rs_state(array('step' => 'Mailboxes: copying the mail store from the backup', 'progress_pct' => 70));
    exec('robocopy.exe "' . $src . '" "' . $tmp . '" /MIR /XJ /R:1 /W:1 /NP /NFL /NDL /NJH /NJS 2>&1', $o6, $rc);
    if ($rc >= 8) {
        $clean();
        return array(0, array('the backup\'s mail store could not be copied (robocopy ' . $rc . ')'));
    }
    file_put_contents($cfg, json_encode(array('@type' => 'RocksDb', 'path' => str_replace('\\', '/', $tmp) . '/'), JSON_UNESCAPED_SLASHES));
    $s = @stream_socket_server('tcp://127.0.0.1:0');
    $port = $s ? (int) substr(strrchr((string) stream_socket_get_name($s, false), ':'), 1) : 0;
    if ($s) {
        fclose($s);
    }
    $pw = bin2hex(random_bytes(16));
    $env = getenv();
    $env['STALWART_RECOVERY_MODE'] = '1';
    $env['STALWART_RECOVERY_MODE_BIND'] = '127.0.0.1';
    $env['STALWART_RECOVERY_MODE_PORT'] = (string) $port;
    $env['STALWART_RECOVERY_ADMIN'] = 'restore:' . $pw;
    $proc = $port > 0 ? proc_open(array($exe, '--config=' . $cfg), array(0 => array('file', 'NUL', 'r'), 1 => array('file', $slog, 'a'), 2 => array('file', $slog, 'a')), $pipes, dirname($exe), $env) : false;
    $from = array('http://127.0.0.1:' . $port, 'restore', $pw);
    $up = false;
    for ($i = 0; $proc && $i < 90 && !$up; $i++) {
        $st = proc_get_status($proc);
        if (!$st['running']) {
            break;
        }
        $up = is_array(sys_winmail::Req($from, '/jmap/session'));
        if (!$up) {
            sleep(1);
        }
    }
    if (!$up) {
        $problems[] = 'the backup\'s mail store could not be opened (see ' . $slog . ')';
    } else {
        rs_state(array('step' => 'Mailboxes: putting back what they are missing', 'progress_pct' => 80));
        list($n, $why) = sys_winmail::RestoreFrom($from, array(sys_winmail::Base(), $admin[0], $admin[1]), $addrs, function ($a, $seen) {
            rs_state(array('step' => 'Mailboxes: ' . $a . ' (' . $seen . ' looked at)'));
        });
        $problems = array_merge($problems, $why);
    }
    if ($proc) {
        proc_terminate($proc);
        proc_close($proc);
    }
    $clean();
    return array($n, $problems);
}

register_shutdown_function(function () use ($mode) {
    $e = error_get_last();
    if ($e !== null && in_array($e['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        $why = 'stopped: ' . $e['message'] . ' (line ' . $e['line'] . ')';
        rs_say('FAILED: ' . $why);
        rs_state(array('running' => false, 'listing' => false, 'result' => 'failed', 'message' => $why, 'finished' => time()));
    }
});

global $zdbh, $dbname;
// (a full restore's last part, in a process of its own: the restored encryption key is the one it encrypts with)
if ($mode === '--put-back') {
    $f = (string) ($argv[2] ?? '');
    $k = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    @unlink($f);
    if (!is_array($k)) {
        exit(1);
    }
    foreach ($k as $n => $v) {
        if ($n === 'offsite_password' && $v !== '') {
            $v = ctrl_secret::Encrypt($v);
        }
        $zdbh->prepare("UPDATE x_settings SET so_value_tx = :v WHERE so_name_vc = :n")->execute(array(':v' => (string) $v, ':n' => (string) $n));
    }
    $ids = $zdbh->query("SELECT DISTINCT dn_vhost_fk FROM x_dns WHERE dn_deleted_ts IS NULL")->fetchAll(PDO::FETCH_COLUMN);
    $zdbh->prepare("UPDATE x_settings SET so_value_tx = :v WHERE so_name_vc = 'dns_hasupdates'")->execute(array(':v' => implode(',', $ids)));
    $zdbh->exec("UPDATE x_settings SET so_value_tx = 'true' WHERE so_name_vc = 'apache_changed'");
    exit(0);
}
$o = array();
foreach (array('offsite_path', 'offsite_user', 'offsite_password') as $k) {
    $o[$k] = (string) ctrl_options::GetSystemOption($k);
}
$root = str_replace('/', '\\', dirname(dirname(dirname(str_replace('\\', '/', (string) ctrl_options::GetSystemOption('apache_vhost'))))));
$path = rtrim(str_replace('/', '\\', $o['offsite_path']), '\\');
$host = preg_replace('/[^A-Za-z0-9._-]/', '', (string) php_uname('n'));
$host = $host !== '' ? $host : 'sentora';
$fail = function ($why) use ($mode) {
    rs_say('FAILED: ' . $why);
    if ($mode === '--list') {
        @file_put_contents(RS_CATALOG, json_encode(array('time' => time(), 'error' => $why)));
        rs_state(array('listing' => false));
    } else {
        rs_state(array('running' => false, 'result' => 'failed', 'message' => $why, 'finished' => time()));
    }
    exit(1);
};
// (the same rules as the copy: a drive path or a share, never inside C:\zpanel)
if ($path === '' || !preg_match('#^([A-Za-z]:\\\\|\\\\\\\\[A-Za-z0-9._-]+\\\\[A-Za-z0-9$._-]+)([A-Za-z0-9 ._()-]+\\\\?)*$#', $path . '\\')
    || strpos($path, '..') !== false || stripos($path . '\\', $root . '\\') === 0) {
    $fail('No off-server backup folder is set (Off-server backup tab).');
}
$share = '';
if (preg_match('#^(\\\\\\\\[^\\\\]+\\\\[^\\\\]+)#', $path, $m) && $o['offsite_user'] !== '') {
    $share = $m[1];
    $pw = $o['offsite_password'] !== '' ? (string) ctrl_secret::Decrypt($o['offsite_password']) : '';
    if (!preg_match('/^[A-Za-z0-9._\\\\@-]{1,104}$/', $o['offsite_user']) || preg_match('/["\r\n]/', $pw)) {
        $fail('The share\'s user or password has characters that can not be passed on.');
    }
    exec('net use ' . $share . ' /delete /y > NUL 2>&1');
    exec('net use ' . $share . ' "' . $pw . '" /user:"' . $o['offsite_user'] . '" /persistent:no 2>&1', $out, $rc);
    if ($rc !== 0) {
        $fail('The share ' . $share . ' refused the login: ' . trim(implode(' ', $out)));
    }
}
$done = function () use ($share) {
    if ($share !== '') {
        exec('net use ' . $share . ' /delete /y > NUL 2>&1');
    }
};
$dirSize = function ($d) {
    $n = 0;
    if (is_dir($d)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $f) {
            $n += $f->isFile() ? $f->getSize() : 0;
        }
    }
    return $n;
};

// (an account's mailboxes on this server: the ones its mail is put back into)
$boxes = function ($u, $list = false) use ($zdbh) {
    $q = $zdbh->prepare("SELECT m.mb_address_vc FROM x_mailboxes m JOIN x_accounts a ON a.ac_id_pk = m.mb_acc_fk WHERE a.ac_user_vc = :u AND a.ac_deleted_ts IS NULL AND m.mb_deleted_ts IS NULL ORDER BY m.mb_address_vc");
    $q->execute(array(':u' => $u));
    $all = $q->fetchAll(PDO::FETCH_COLUMN);
    return $list ? $all : count($all);
};

// --- the nights in the folder, of every server that copies there
if ($mode === '--list') {
    rs_state(array('listing' => true, 'step' => 'Reading ' . $path));
    $snaps = array();
    foreach ((array) @scandir($path) as $srv) {
        if (!preg_match('/^[A-Za-z0-9._-]{1,253}$/', (string) $srv) || $srv[0] === '.' || !is_dir($path . '\\' . $srv)) {
            continue;
        }
        $sizes = array();
        foreach ((array) @scandir($path . '\\' . $srv) as $night) {
            $mf = $path . '\\' . $srv . '\\' . $night . '\\manifest.json';
            if (!preg_match('/^20\d{2}-\d{2}-\d{2}$/', (string) $night) || !is_file($mf)) {
                continue;
            }
            $m = json_decode((string) @file_get_contents($mf), true);
            if (!is_array($m)) {
                continue;
            }
            $dbs = array_values(array_filter((array) ($m['databases'] ?? array()), function ($d) { return preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $d); }));
            $accounts = array();
            foreach ((array) ($m['accounts'] ?? array()) as $u) {
                $u = (string) $u;
                if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $u)) {
                    continue;
                }
                if (!isset($sizes[$u])) {
                    $sizes[$u] = (int) round($dirSize($path . '\\' . $srv . '\\files\\hostdata\\' . $u) / 1048576);
                }
                $q = $zdbh->prepare("SELECT v.vh_name_vc FROM x_vhosts v JOIN x_accounts a ON a.ac_id_pk = v.vh_acc_fk WHERE a.ac_user_vc = :u AND a.ac_deleted_ts IS NULL AND v.vh_deleted_ts IS NULL ORDER BY v.vh_name_vc");
                $q->execute(array(':u' => $u));
                $accounts[] = array('username' => $u, 'domains' => $q->fetchAll(PDO::FETCH_COLUMN),
                    'databases' => array_values(array_filter($dbs, function ($d) use ($u) { return stripos($d, $u . '_') === 0; })),
                    'mailboxes' => $boxes($u), 'size_mb' => $sizes[$u]);
            }
            $snaps[] = array('server' => $srv, 'date' => $night, 'format' => 2, 'windows' => true, 'sentora' => (string) ($m['version'] ?? ''), 'panel' => '',
                'accounts' => $accounts, 'databases' => $dbs, 'mail' => !empty($m['mail']) && is_dir($path . '\\' . $srv . '\\files\\mail'));
        }
    }
    usort($snaps, function ($a, $b) { return strcmp($b['date'] . $b['server'], $a['date'] . $a['server']); });
    $done();
    @file_put_contents(RS_CATALOG, json_encode(array('time' => time(), 'target' => $path, 'this_server' => $host, 'snapshots' => $snaps)));
    rs_state(array('listing' => false, 'step' => ''));
    rs_say('read ' . count($snaps) . ' night(s) in ' . $path);
    exit(0);
}

// --- the whole panel
if ($mode === '--full') {
    $srv = (string) ($argv[2] ?? '');
    $date = (string) ($argv[3] ?? '');
    if (!preg_match('/^[A-Za-z0-9._-]{1,253}$/', $srv) || $srv[0] === '.' || !preg_match('/^20\d{2}-\d{2}-\d{2}$/', $date) || ($argv[4] ?? '') !== '--yes') {
        $fail('The restore request is not valid.');
    }
    $lock = @fopen(sys_get_temp_dir() . '\\sentora-offsite-restore.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        $fail('A restore is already running.');
    }
    rs_state(array('running' => true, 'listing' => false, 'snapshot' => $srv . ' ' . $date, 'step' => 'Starting', 'progress_pct' => 0, 'progress_bytes' => 0, 'started' => time()), true);
    rs_say('restore of the whole panel from ' . $srv . ' ' . $date);
    $night = $path . '\\' . $srv . '\\' . $date;
    $man = json_decode((string) @file_get_contents($night . '\\manifest.json'), true);
    if (!is_array($man) || !is_file($night . '\\databases\\sentora_core.sql.gz')) {
        $done();
        $fail('The night ' . $date . ' of ' . $srv . ' is not in ' . $path . ', or it has no dump of the panel\'s database.');
    }
    $panelDir = rtrim(str_replace('/', '\\', (string) ctrl_options::GetSystemOption('sentora_root')), '\\');
    $logFile = rtrim(str_replace('/', '\\', (string) ctrl_options::GetSystemOption('log_dir')), '\\') . '\\panel\\panel-restore.log';
    $rootPw = trim((string) @file_get_contents($root . '\\configs\\mysql\\root-password.txt'));
    $dump = str_replace('/', '\\', (string) ctrl_options::GetSystemOption('mysqldump_exe'));
    $mysql = dirname($dump) . '\\mysql.exe';
    $cnf = sys_get_temp_dir() . '\\sentora-restore-' . bin2hex(random_bytes(6)) . '.cnf';
    file_put_contents($cnf, "[client]\r\nuser=root\r\npassword=\"" . addcslashes($rootPw, "\"\\") . "\"\r\nhost=127.0.0.1\r\n");
    $problems = array();

    // 1. what is here now: every database and the settings folder (Administrators and SYSTEM only)
    rs_state(array('step' => 'Saving this server as it is now', 'progress_pct' => 2));
    $saved = $root . '\\data\\before-restore';
    if (!is_dir($saved)) {
        @mkdir($saved, 0700, true);
        exec('icacls.exe "' . $saved . '" /inheritance:r /grant:r *S-1-5-18:(OI)(CI)F *S-1-5-32-544:(OI)(CI)F 2>&1');
    }
    $keep = $saved . '\\full-' . date('Ymd-His');
    @mkdir($keep . '\\databases', 0700, true);
    try {
        $my = new PDO('mysql:host=127.0.0.1', 'root', $rootPw, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
        $now = $my->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        @unlink($cnf);
        $done();
        $fail('MySQL could not be reached as root (' . $e->getMessage() . '): nothing was changed.');
    }
    foreach ($now as $db) {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $db) || in_array(strtolower((string) $db), array('information_schema', 'performance_schema', 'sys', 'mysql'), true)) {
            continue;
        }
        exec('"' . $dump . '" --defaults-extra-file="' . $cnf . '" --single-transaction --routines --events --databases ' . $db . ' > "' . $keep . '\\databases\\' . $db . '.sql" 2> NUL', $o1, $rc);
        if ($rc !== 0) {
            @unlink($cnf);
            $done();
            $fail('The database ' . $db . ' could not be saved first: nothing was changed.');
        }
    }
    exec('robocopy.exe "' . $root . '\\configs" "' . $keep . '\\configs" /E /XJ /R:1 /W:1 /NP /NFL /NDL /NJH /NJS 2>&1', $o1, $rc);
    @copy($panelDir . '\\cnf\\security.php', $keep . '\\security.php');
    if ($rc >= 8) {
        @unlink($cnf);
        $done();
        $fail('The settings folder could not be saved first (robocopy ' . $rc . '): nothing was changed.');
    }

    // 2. what this server keeps: its name and address, its off-server backup settings (the password decrypted now: it
    // is encrypted again with the restored key at the end)
    $k = array();
    foreach (array('sentora_domain', 'server_ip', 'offsite_enabled', 'offsite_server', 'offsite_port', 'offsite_user', 'offsite_password', 'offsite_path', 'offsite_time', 'offsite_keep', 'offsite_mail', 'offsite_target') as $n) {
        $v = ctrl_options::GetSystemOption($n);
        if ($v === false || $v === null) {
            continue;
        }
        if ($n === 'offsite_password' && $v !== '') {
            $p = ctrl_secret::Decrypt($v);
            $v = ($p === false) ? '' : $p;
        }
        $k[$n] = (string) $v;
    }
    $kf = $keep . '\\keep.json';
    file_put_contents($kf, json_encode($k));

    // 3. the databases (the panel's own first), then the hosting accounts' MySQL users
    $load = function ($db) use ($night, $mysql, $cnf) {
        $sql = sys_get_temp_dir() . '\\sentora-restore-' . $db . '.sql';
        $in = gzopen($night . '\\databases\\' . $db . '.sql.gz', 'rb');
        $out = fopen($sql, 'wb');
        fwrite($out, 'DROP DATABASE IF EXISTS `' . $db . "`;\n");
        while (!gzeof($in)) {
            fwrite($out, (string) gzread($in, 1048576));
        }
        gzclose($in);
        fclose($out);
        exec('cmd.exe /c ""' . $mysql . '" --defaults-extra-file="' . $cnf . '" < "' . $sql . '" 2>&1"', $o3, $rc);
        @unlink($sql);
        return $rc === 0 ? '' : substr(trim(implode(' ', $o3)), 0, 200);
    };
    rs_state(array('step' => 'Databases: sentora_core', 'progress_pct' => 10));
    rs_say('database sentora_core');
    $why = $load('sentora_core');
    if ($why !== '') {
        @unlink($cnf);
        @unlink($kf);
        $done();
        $fail('The panel\'s database did not load (' . $why . '): the one from before is in ' . $keep . '.');
    }
    $zdbh->exec('USE `' . $dbname . '`');
    $dumps = array();
    foreach ((array) glob($night . '\\databases\\*.sql.gz') as $f) {
        $db = basename((string) $f, '.sql.gz');
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $db) && !in_array(strtolower($db), array('sentora_core', 'users', 'mysql', 'sys', 'information_schema', 'performance_schema'), true)) {
            $dumps[] = $db;
        }
    }
    foreach ($dumps as $i => $db) {
        rs_state(array('step' => 'Databases: ' . $db, 'progress_pct' => 10 + (int) (30 * ($i + 1) / max(1, count($dumps)))));
        rs_say('database ' . $db);
        $why = $load($db);
        if ($why !== '') {
            $problems[] = 'the database ' . $db . ' did not load (' . $why . ')';
        }
    }
    @unlink($cnf);
    if (is_file($night . '\\databases\\users.sql.gz')) {
        $bad = 0;
        foreach (preg_split('/;\r?\n/', (string) @file_get_contents('compress.zlib://' . $night . '\\databases\\users.sql.gz')) as $st) {
            $st = trim($st);
            if ($st === '' || !preg_match('/^(CREATE USER IF NOT EXISTS|GRANT) /', $st)) {
                continue;
            }
            try {
                $my->exec($st);
            } catch (Exception $e) {
                $bad++;
            }
        }
        $my->exec('FLUSH PRIVILEGES');
        if ($bad) {
            $problems[] = $bad . ' MySQL user line(s) were not applied';
        }
    }
    $my = null;

    // 4. the panel's encryption key, Matomo's salt (its tokens are hashed with it) and the certificates
    rs_state(array('step' => 'The encryption key and the certificates', 'progress_pct' => 45));
    if (is_file($night . '\\config\\security.php')) {
        @copy($night . '\\config\\security.php', $panelDir . '\\cnf\\security.php');
    } else {
        $problems[] = 'the night has no encryption key (made before 2027.115): passwords the panel keeps encrypted must be typed again';
    }
    $mconf = $panelDir . '\\etc\\apps\\matomo\\config\\config.ini.php';
    if (is_file($mconf)) {
        $old = (string) @file_get_contents($night . '\\config\\matomo-config.ini.php');
        $cur = (string) file_get_contents($mconf);
        if (preg_match('/^[ \t]*salt[ \t]*=[ \t]*"([0-9A-Za-z]{16,128})"[ \t]*$/m', $old, $sm) && preg_match('/^[ \t]*salt[ \t]*=.*$/m', $cur)) {
            file_put_contents($mconf, preg_replace('/^[ \t]*salt[ \t]*=.*$/m', 'salt = "' . $sm[1] . '"', $cur, 1));
            rs_say('Matomo: its tokens work again (the salt of the restored server\'s Matomo)');
        } else {
            $zdbh->exec("UPDATE x_settings SET so_value_tx = '' WHERE so_name_vc = 'matomo_importer_token'");
            rs_say('Matomo: the night has no Matomo settings; its log importer gets a new token');
        }
    }
    if (is_dir($path . '\\' . $srv . '\\files\\certs')) {
        exec('robocopy.exe "' . $path . '\\' . $srv . '\\files\\certs" "' . $root . '\\data\\sentora\\certs" /E /XJ /R:1 /W:1 /NP /NFL /NDL /NJH /NJS 2>&1', $o4, $rc);
        if ($rc >= 8) {
            $problems[] = 'the certificates were not all copied back (robocopy ' . $rc . ')';
        }
    }

    // 5. what this server keeps, back in (a process of its own: the restored key); every website and zone written again
    exec('"' . PHP_BINARY . '" -q "' . __FILE__ . '" --put-back "' . $kf . '" 2>&1', $o5, $rc);
    @unlink($kf);
    if ($rc !== 0) {
        $problems[] = 'this server\'s own settings (name, address, off-server backup) could not be put back: check them on their pages';
    }

    // 6. the daemon makes the accounts' Windows users, folders, PHP, websites, zones and mailboxes
    // (into a log of its own: this run's own output already goes to panel-restore.log through cmd, and cmd opens a file it
    // writes to for itself only, so a second cmd may not write there)
    $daemonLog = preg_replace('/\.log$/', '-daemon.log', $logFile);
    $daemon = function () use ($panelDir, $daemonLog) {
        exec('cmd.exe /c "cd /d "' . $panelDir . '" && "' . PHP_BINARY . '" -q bin\\daemon.php >> "' . $daemonLog . '" 2>&1"', $o6, $rc);
        return $rc;
    };
    rs_state(array('step' => 'Rebuilding the accounts, websites, PHP, DNS and mailboxes (daemon run)', 'progress_pct' => 50));
    rs_say('daemon run');
    if ($daemon() !== 0) {
        $problems[] = 'the daemon run reported problems (see logs\\panel\\panel-restore-daemon.log)';
    }

    // 7. every account's websites, then the mailboxes' mail
    $users = array_values(array_filter((array) ($man['accounts'] ?? array()), function ($u) { return (bool) preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) $u); }));
    foreach ($users as $i => $u) {
        $src = $path . '\\' . $srv . '\\files\\hostdata\\' . $u;
        if (!is_dir($src)) {
            continue;
        }
        rs_state(array('step' => 'Websites: ' . $u, 'progress_pct' => 55 + (int) (10 * ($i + 1) / max(1, count($users)))));
        exec('robocopy.exe "' . $src . '" "' . $root . '\\hostdata\\' . $u . '" /E /XJ /COPY:DAT /R:1 /W:1 /NP /NFL /NDL /NJH /NJS 2>&1', $o7, $rc);
        if ($rc >= 8) {
            $problems[] = 'the websites of ' . $u . ' were not copied back in full (robocopy ' . $rc . ')';
        }
    }
    $mailN = null;
    if (!empty($man['mail']) && is_dir($path . '\\' . $srv . '\\files\\mail')) {
        $addrs = $zdbh->query("SELECT mb_address_vc FROM x_mailboxes WHERE mb_deleted_ts IS NULL ORDER BY mb_address_vc")->fetchAll(PDO::FETCH_COLUMN);
        if ($addrs) {
            list($mailN, $why) = rs_mail($path . '\\' . $srv . '\\files\\mail', $addrs, $root);
            $problems = array_merge($problems, $why);
        }
    }

    // 8. once more, so everything made from the restored files is in place
    rs_state(array('step' => 'A last daemon run', 'progress_pct' => 95));
    $daemon();
    $done();
    flock($lock, LOCK_UN);
    fclose($lock);
    $msg = 'The panel was restored from ' . $srv . ' ' . $date . ($mailN !== null ? ' (' . $mailN . ' message(s) put back)' : '') . '. What was here before is in ' . $keep . '.'
        . ($problems ? ' Problems: ' . implode('; ', $problems) . '.' : '');
    rs_state(array('running' => false, 'result' => $problems ? 'partial' : 'ok', 'message' => $msg, 'finished' => time(), 'step' => '', 'progress_pct' => 100));
    rs_say($msg);
    exit($problems ? 1 : 0);
}

// --- one account
$srv = (string) ($argv[2] ?? '');
$date = (string) ($argv[3] ?? '');
$user = (string) ($argv[4] ?? '');
$parts = array_slice($argv, 5);
if (!preg_match('/^[A-Za-z0-9._-]{1,253}$/', $srv) || $srv[0] === '.' || !preg_match('/^20\d{2}-\d{2}-\d{2}$/', $date) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $user)) {
    $fail('The restore request is not valid.');
}
$lock = @fopen(sys_get_temp_dir() . '\\sentora-offsite-restore.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    $fail('A restore is already running.');
}
rs_state(array('running' => true, 'listing' => false, 'snapshot' => $srv . ' ' . $date, 'step' => 'Starting', 'progress_pct' => 0, 'progress_bytes' => 0, 'started' => time()), true);
rs_say('restore of ' . $user . ' from ' . $srv . ' ' . $date . ' (' . implode(', ', $parts) . ')');
$acc = $zdbh->prepare("SELECT ac_id_pk FROM x_accounts WHERE ac_user_vc = :u AND ac_deleted_ts IS NULL");
$acc->execute(array(':u' => $user));
$accId = (int) $acc->fetchColumn();
if ($accId <= 0) {
    $done();
    $fail('The account ' . $user . ' is not on this server: make it in Manage Clients first.');
}
$night = $path . '\\' . $srv . '\\' . $date;
if (!is_file($night . '\\manifest.json')) {
    $done();
    $fail('The night ' . $date . ' of ' . $srv . ' is not in ' . $path . '.');
}
// what the account has now is kept first (Administrators and SYSTEM only)
$saved = $root . '\\data\\before-restore';
if (!is_dir($saved)) {
    @mkdir($saved, 0700, true);
    exec('icacls.exe "' . $saved . '" /inheritance:r /grant:r *S-1-5-18:(OI)(CI)F *S-1-5-32-544:(OI)(CI)F 2>&1');
}
$keep = $saved . '\\' . $user . '-' . date('Ymd-His');
@mkdir($keep . '\\databases', 0700, true);
$problems = array();
$did = array();

if (in_array('databases', $parts, true)) {
    rs_state(array('step' => 'Databases', 'progress_pct' => 5));
    $rootPw = trim((string) @file_get_contents($root . '\\configs\\mysql\\root-password.txt'));
    $dump = str_replace('/', '\\', (string) ctrl_options::GetSystemOption('mysqldump_exe'));
    $mysql = dirname($dump) . '\\mysql.exe';
    $cnf = sys_get_temp_dir() . '\\sentora-restore-' . bin2hex(random_bytes(6)) . '.cnf';
    file_put_contents($cnf, "[client]\r\nuser=root\r\npassword=\"" . addcslashes($rootPw, "\"\\") . "\"\r\nhost=127.0.0.1\r\n");
    $q = $zdbh->prepare("SELECT my_name_vc FROM x_mysql_databases WHERE my_acc_fk = :a AND my_deleted_ts IS NULL");
    $q->execute(array(':a' => $accId));
    $n = 0;
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $db) {
        $db = (string) $db;
        $gz = $night . '\\databases\\' . $db . '.sql.gz';
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $db) || !is_file($gz)) {
            if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $db)) {
                $problems[] = 'the database ' . $db . ' is not in that night';
            }
            continue;
        }
        rs_say('database ' . $db);
        rs_state(array('step' => 'Databases: ' . $db));
        exec('"' . $dump . '" --defaults-extra-file="' . $cnf . '" --single-transaction --routines --events --databases ' . $db . ' > "' . $keep . '\\databases\\' . $db . '.sql" 2> NUL', $o2, $rc);
        if ($rc !== 0) {
            $problems[] = 'the database ' . $db . ' could not be saved first, so it was left as it is';
            continue;
        }
        $sql = sys_get_temp_dir() . '\\sentora-restore-' . $db . '.sql';
        $in = gzopen($gz, 'rb');
        $out = fopen($sql, 'wb');
        // (the dump makes the database again; it goes first, so no table the night did not have is left)
        fwrite($out, 'DROP DATABASE IF EXISTS `' . $db . "`;\n");
        while (!gzeof($in)) {
            fwrite($out, (string) gzread($in, 1048576));
        }
        gzclose($in);
        fclose($out);
        exec('cmd.exe /c ""' . $mysql . '" --defaults-extra-file="' . $cnf . '" < "' . $sql . '" 2>&1"', $o3, $rc);
        @unlink($sql);
        if ($rc !== 0) {
            $problems[] = 'the database ' . $db . ' could not be restored (' . substr(trim(implode(' ', $o3)), 0, 200) . '): its copy from before is in ' . $keep;
            continue;
        }
        $n++;
    }
    @unlink($cnf);
    $did[] = $n . ' database(s)';
}

if (in_array('files', $parts, true)) {
    $src = $path . '\\' . $srv . '\\files\\hostdata\\' . $user;
    $dst = $root . '\\hostdata\\' . $user;
    if (!is_dir($src)) {
        $problems[] = 'the backup has no websites of ' . $user;
    } else {
        rs_state(array('step' => 'Saving the websites as they are now', 'progress_pct' => 40));
        exec('robocopy.exe "' . $dst . '" "' . $keep . '\\hostdata" /E /XJ /R:1 /W:1 /NP /NFL /NDL /NJH /NJS 2>&1', $o4, $rc);
        if ($rc >= 8) {
            $problems[] = 'the websites could not be saved first (robocopy ' . $rc . '), so they were left as they are';
        } else {
            rs_state(array('step' => 'Websites', 'progress_pct' => 60));
            // (the files take the account folder's rights, not the copy's; links and junctions are not followed)
            exec('robocopy.exe "' . $src . '" "' . $dst . '" ' . (in_array('exact', $parts, true) ? '/MIR' : '/E') . ' /XJ /COPY:DAT /R:1 /W:1 /NP /NFL /NDL /NJH /NJS 2>&1', $o5, $rc);
            if ($rc >= 8) {
                $problems[] = 'the websites were not copied back in full (robocopy ' . $rc . ')';
            } else {
                $did[] = 'the websites (the latest copy)';
            }
        }
    }
}
if (in_array('mail', $parts, true)) {
    $src = $path . '\\' . $srv . '\\files\\mail';
    $addrs = $boxes($user, true);
    if (!is_dir($src)) {
        $problems[] = 'the backup has no mailboxes ("Include the mailboxes" was off)';
    } elseif (!$addrs) {
        $problems[] = $user . ' has no mailboxes on this server: make them in Mailboxes first, then restore again';
    } else {
        list($n, $why) = rs_mail($src, $addrs, $root);
        $problems = array_merge($problems, $why);
        $did[] = $n . ' message(s) put back in ' . count($addrs) . ' mailbox(es)';
    }
}

$done();
flock($lock, LOCK_UN);
fclose($lock);
$msg = ($did ? 'Restored ' . implode(' and ', $did) . ' of ' . $user . '.' : 'Nothing was restored.') . ' What it had before is in ' . $keep . '.'
    . ($problems ? ' Problems: ' . implode('; ', $problems) . '.' : '');
rs_state(array('running' => false, 'result' => $problems ? ($did ? 'partial' : 'failed') : 'ok', 'message' => $msg, 'finished' => time(), 'step' => '', 'progress_pct' => 100));
rs_say($msg);
exit($problems ? 1 : 0);
