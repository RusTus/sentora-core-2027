<?php

/**
 * Core class: updates of SOGo where Sentora builds it itself (AlmaLinux, Rocky, RHEL, Fedora).
 *
 * @package Sentora
 * @license GPL-3.0 https://www.gnu.org/licenses/gpl-3.0.html
 *
 * Written by RusTus, 2026-12-03
 */

/**
 * On AlmaLinux, Rocky, RHEL and Fedora SOGo is Sentora's own build in /opt/sentora-sogo (GitHub:
 * sentora-installers-2027, Actions > SOGo bundle, on the "current" release as
 * sentora-sogo-<system>-amd64.tar.gz). The system's updates do not touch it, so once a day the daemon
 * compares the installed build (its SHA-256 in /opt/sentora-sogo/BUNDLE-SHA256, written by the installer
 * and by bin/sentora-sogo-install) with the release's. When they differ the administrators get a notice
 * and Mail Config an Update button; the daemon then runs bin/sentora-sogo-install --yes (checked against
 * the SHA-256, the old build back if the new one does not answer). Debian and Ubuntu get SOGo from
 * their own packages: nothing to do there.
 */
class sys_sogobundle
{

    /** The repository and release the bundles come from (as bin/sentora-sogo-install). */
    const REPO = 'RusTus/sentora-installers-2027';
    const TAG = 'current';

    /** Settings (hidden): the last check (JSON), the Update asked for, and its outcome. */
    const STATE = 'sogo_bundle_state';
    const REQUEST = 'sogo_bundle_update_request';
    const RESULT = 'sogo_bundle_update_result';

    /** The notice's key. */
    const NOTICE = 'sogo-bundle-update';

    /**
     * The folder of Sentora's SOGo build ('' where SOGo is not Sentora's build or not installed).
     *
     * @return string
     */
    static function Prefix()
    {
        if (sys_versions::IsWindows() || !in_array(sys_platform::Get('php_bundle_tag'), array('alma10', 'fedora45'), true)) {
            return '';
        }
        $bin = (string) sys_platform::Get('sogo_bin');
        $p = dirname(dirname($bin));
        return ($bin !== '' && $p !== '/' && is_file($p . '/sbin/sogod') && is_file($p . '/BUILD-INFO')) ? $p : '';
    }

    /**
     * The installed build: array('version', 'built', 'sha256') ('' each when unknown).
     *
     * @return array<string, string>
     */
    static function Installed()
    {
        $p = self::Prefix();
        $info = $p !== '' ? (string) @file_get_contents($p . '/BUILD-INFO') : '';
        $v = preg_match('/^sogo=([0-9][0-9A-Za-z.\-]*)$/m', $info, $m) ? $m[1] : '';
        $b = preg_match('/^built=([0-9][0-9: \-]*[0-9])( UTC)?$/m', $info, $m) ? trim($m[1]) : '';
        $sum = $p !== '' ? trim((string) @file_get_contents($p . '/BUNDLE-SHA256')) : '';
        return array('version' => $v, 'built' => $b, 'sha256' => preg_match('/^[0-9a-f]{64}$/', $sum) ? $sum : '');
    }

    /**
     * Read a hidden setting of this class ('' when it is not there).
     *
     * @param string $name One of the constants above.
     * @return string
     */
    static function Setting($name)
    {
        $v = ctrl_options::GetSystemOption($name);
        return $v === false ? '' : (string) $v;
    }

    /**
     * Write a hidden setting of this class (made when it is not there).
     *
     * @param string $name One of the constants above.
     * @param string $value The value.
     * @return void
     */
    static function Save($name, $value)
    {
        global $zdbh;
        if ((int) $zdbh->query("SELECT COUNT(*) FROM x_settings WHERE so_name_vc = " . $zdbh->quote($name))->fetchColumn() === 0) {
            $zdbh->prepare("INSERT INTO x_settings (so_name_vc, so_cleanname_vc, so_value_tx, so_defvalues_tx, so_desc_tx, so_module_vc, so_usereditable_en)
                VALUES (:n, :c, '', NULL, 'SOGo: updates of Sentora''s build (written by the panel and the daemon).', 'Mail Config', 'false')")
                ->execute(array(':n' => $name, ':c' => ucfirst(str_replace('_', ' ', $name))));
        }
        $zdbh->prepare("UPDATE x_settings SET so_value_tx = :v WHERE so_name_vc = :n")->execute(array(':v' => $value, ':n' => $name));
    }

    /**
     * The last check: array('checked' => time, 'state' => 'ready'|'current'|'', 'published' => 'Y-m-d', 'error' => text,
     * 'sha256' => the release's build).
     *
     * @return array<string, mixed>
     */
    static function State()
    {
        $s = json_decode(self::Setting(self::STATE), true);
        return is_array($s) ? $s : array('checked' => 0, 'state' => '', 'published' => '', 'error' => '');
    }

    /**
     * The last Update's outcome: array('ok' => bool, 'text' => string, 'time' => int), or null.
     *
     * @return array<string, mixed>|null
     */
    static function Result()
    {
        $r = json_decode(self::Setting(self::RESULT), true);
        return is_array($r) ? $r : null;
    }

    /**
     * Compare the installed build with the release's, save the result, and send or take away the notice.
     *
     * @return string What happened, for the daemon's log.
     */
    static function Check()
    {
        $state = array('checked' => time(), 'state' => '', 'published' => '', 'error' => '', 'sha256' => '');
        $p = self::Prefix();
        if ($p === '') {
            self::Save(self::STATE, json_encode($state));
            ctrl_notices::Withdraw(self::NOTICE, 0);
            return '';
        }
        $name = 'sentora-sogo-' . sys_platform::Get('php_bundle_tag') . '-amd64.tar.gz';
        $rel = json_decode((string) sys_phpbundles::Fetch('https://api.github.com/repos/' . self::REPO . '/releases/tags/' . self::TAG), true);
        $want = '';
        if (is_array($rel)) {
            foreach ((array) ($rel['assets'] ?? array()) as $a) {
                if (($a['name'] ?? '') === $name && preg_match('/^sha256:([0-9a-f]{64})$/', (string) ($a['digest'] ?? ''), $m)) {
                    $want = $m[1];
                    $state['published'] = substr((string) ($a['updated_at'] ?? ''), 0, 10);
                }
            }
        }
        if ($want === '') {
            $state['error'] = 'The release\'s list of files could not be read from GitHub (or it has no ' . $name . ').';
            self::Save(self::STATE, json_encode($state));
            return 'SOGo: ' . $state['error'];
        }
        $state['sha256'] = $want;
        return self::Compare($state);
    }

    /**
     * Compare the installed build with the release's build of a check, save it and send or take away the notice.
     *
     * @param array<string, mixed> $state A check with the release's 'sha256'.
     * @return string What happened, for the daemon's log.
     */
    static function Compare(array $state)
    {
        $mine = self::Installed();
        $state['state'] = $mine['sha256'] === $state['sha256'] ? 'current' : 'ready';
        self::Save(self::STATE, json_encode($state));
        return self::Notice($state, $mine);
    }

    /**
     * Send the administrators' notice for the last check, or take it away when SOGo is current.
     *
     * @param array<string, mixed> $state The check (see State()).
     * @param array<string, string> $mine The installed build (see Installed()).
     * @return string What happened, for the daemon's log.
     */
    static function Notice(array $state, array $mine)
    {
        if ($state['state'] !== 'ready') {
            $n = ctrl_notices::Withdraw(self::NOTICE, 0);
            return 'SOGo: the release\'s build' . ($n ? '; took the notice away.' : '.');
        }
        $body = 'A new build of SOGo (webmail, calendars, contacts, ActiveSync) is on the release'
            . ($state['published'] !== '' ? ' (' . $state['published'] . ')' : '') . '; this server runs SOGo '
            . ($mine['version'] !== '' ? $mine['version'] : '(unknown)') . ($mine['built'] !== '' ? ', built ' . substr($mine['built'], 0, 10) : '') . '.'
            . "\n" . 'New builds usually carry SOGo\'s security fixes. Its settings and the mail are kept.'
            . "\n" . '[Update in Mail Config](./?module=mail_admin): webmail and phones pause for a few seconds.';
        $id = ctrl_notices::Send(array('scope' => 'groups', 'targets' => array(1), 'type' => 'info',
            'title' => 'A SOGo update is ready', 'body' => $body, 'closable' => 'login',
            'key' => self::NOTICE, 'source' => 'mail_admin'));
        return 'SOGo: a new build is ready' . ($id ? '; the administrators have a notice.' : '; the notice was refused: ' . ctrl_notices::$error);
    }

    /**
     * Ask the daemon to install the release's build (Mail Config's Update button).
     *
     * @return bool False when no update is ready.
     */
    static function Request()
    {
        $s = self::State();
        if (self::Prefix() === '' || ($s['state'] ?? '') !== 'ready') {
            return false;
        }
        self::Save(self::REQUEST, '1');
        return true;
    }

    /**
     * Whether an Update was asked for and the daemon has not run it yet.
     *
     * @return bool
     */
    static function Pending()
    {
        return self::Setting(self::REQUEST) !== '';
    }

    /**
     * Daemon (root): run an Update asked for in Mail Config, and check once a day.
     *
     * @return string What happened, for the daemon's log ('' when nothing).
     */
    static function DaemonRun()
    {
        $out = '';
        if (self::Pending()) {
            self::Save(self::REQUEST, '');
            if (self::Prefix() !== '' && function_exists('posix_geteuid') && posix_geteuid() === 0) {
                $bin = rtrim((string) ctrl_options::GetSystemOption('sentora_root'), '/') . '/bin/sentora-sogo-install';
                $lines = array();
                exec('/bin/bash ' . escapeshellarg($bin) . ' --yes 2>&1', $lines, $rc);
                $last = trim((string) end($lines));
                self::Save(self::RESULT, json_encode(array('ok' => $rc === 0, 'text' => mb_substr($last, 0, 300), 'time' => time())));
                $out .= 'SOGo update: ' . ($rc === 0 ? 'done' : 'FAILED') . ' (' . $last . ')' . fs_filehandler::NewLine();
                // the release's build is known from the last check: no second call to GitHub (it limits calls without a login)
                $s = self::State();
                return $out . (preg_match('/^[0-9a-f]{64}$/', (string) ($s['sha256'] ?? '')) ? self::Compare($s) : self::Check());
            }
            $out .= 'SOGo update request ignored (SOGo is not Sentora\'s build here).' . fs_filehandler::NewLine();
        }
        $s = self::State();
        // once a day; every hour after a check that could not read the release
        if ((int) $s['checked'] < time() - (!empty($s['error']) ? 3600 : 86400)) {
            $out .= self::Check();
        }
        return $out;
    }

}
