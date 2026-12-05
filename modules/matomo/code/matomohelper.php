<?php

/**
 * Matomo for Sentora: shared code for the panel page and the daemon jobs.
 *
 * Matomo (etc/apps/matomo, Matomo 5) runs in the panel's own PHP pool. Every
 * domain and subdomain gets a Matomo site, every account a view-only Matomo user
 * for exactly its own domains (the panel opens Matomo with that user's token).
 * Visits come from the web server logs (imported every hour) or, per domain,
 * from the tracking code the site owner adds to their pages.
 *
 * Written by RusTus, 2026-11-26
 */
class matomo_helper
{

    /** Where Matomo is installed. */
    const APP_DIR = '/etc/sentora/panel/etc/apps/matomo/';
    /** Folder for the files the daemon hands to Matomo (sync spec, log chunks, token). */
    const SPEC_DIR = '/var/lib/sentora/matomo/';

    /**
     * Create the module's tables if they do not exist (once per request).
     *
     * @global db_driver $zdbh The panel's database connection.
     * @return void
     */
    static function Ensure()
    {
        global $zdbh;
        static $done = false;
        if ($done) {
            return;
        }
        $zdbh->exec("CREATE TABLE IF NOT EXISTS x_matomo_sites (
            ms_domain_vc VARCHAR(255) NOT NULL PRIMARY KEY, ms_acc_fk INT NOT NULL, ms_idsite_in INT NOT NULL DEFAULT 0,
            ms_source_vc VARCHAR(8) NOT NULL DEFAULT 'log', ms_offset_bi BIGINT NOT NULL DEFAULT 0, ms_inode_bi BIGINT NOT NULL DEFAULT 0,
            ms_deleted_in TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB");
        $zdbh->exec("CREATE TABLE IF NOT EXISTS x_matomo_users (
            mu_acc_fk INT NOT NULL PRIMARY KEY, mu_login_vc VARCHAR(100) NOT NULL, mu_token_vc VARCHAR(64) NULL) ENGINE=InnoDB");
        $done = true;
    }

        /**
     * Matomo's folder: the panel's etc/apps/matomo (on Windows under sentora_root).
     *
     * @return string With a slash at the end.
     */
    static function AppDir()
    {
        if (sys_versions::IsWindows()) {
            return rtrim(str_replace('\\', '/', (string) ctrl_options::GetSystemOption('sentora_root')), '/') . '/etc/apps/matomo/';
        }
        return self::APP_DIR;
    }

/**
     * Check that Matomo and its SentoraSync plugin are installed.
     *
     * @return bool
     */
    static function Installed()
    {
        // (only once Matomo's own setup has finished: while its setup pages run, the settings file is there without the
        // database login or with installation_in_progress, and the sync changing it then loses the login Matomo writes)
        $c = @file_get_contents(self::AppDir() . 'config/config.ini.php');
        return is_string($c) && is_dir(self::AppDir() . 'plugins/SentoraSync')
            && preg_match('/^\s*username\s*=\s*"[^"]+"/m', $c) && !preg_match('/^\s*installation_in_progress\s*=\s*"?1/m', $c);
    }

    /**
     * The log importer's Matomo token: kept in one x_settings row (the installer makes it, empty).
     * Panels before 2027.60 saved each new token as another row while reading the first, empty one,
     * so the hourly import never started and the 5-minute sync made a new token every run: those
     * rows are folded into one here, keeping the newest token.
     *
     * @global db_driver $zdbh The panel's database connection.
     * @param string|null $token A new token to keep; null only tidies.
     * @return string The token kept ('' when there is none).
     */
    static function ImporterToken($token = null)
    {
        global $zdbh;
        $rows = $zdbh->query("SELECT so_id_pk, so_value_tx FROM x_settings WHERE so_name_vc = 'matomo_importer_token' ORDER BY so_id_pk")->fetchAll(PDO::FETCH_ASSOC);
        $keep = '';
        foreach ($rows as $r) {
            if (preg_match('/^[0-9a-f]{32,64}$/', (string) $r['so_value_tx'])) {
                $keep = (string) $r['so_value_tx'];
            }
        }
        if ($token !== null && preg_match('/^[0-9a-f]{32,64}$/', $token)) {
            $keep = $token;
        }
        if (!$rows) {
            $zdbh->prepare("INSERT INTO x_settings (so_name_vc, so_cleanname_vc, so_value_tx, so_desc_tx, so_module_vc, so_usereditable_en)
                VALUES ('matomo_importer_token', 'Matomo importer token', :v, 'Token of the Matomo super user the daemon uses for log import (set automatically).', 'Matomo', 'false')")
                ->execute(array(':v' => $keep));
            return $keep;
        }
        $first = (int) $rows[0]['so_id_pk'];
        if ((string) $rows[0]['so_value_tx'] !== $keep) {
            $zdbh->prepare("UPDATE x_settings SET so_value_tx = :v WHERE so_id_pk = :id")->execute(array(':v' => $keep, ':id' => $first));
        }
        if (count($rows) > 1) {
            $zdbh->prepare("DELETE FROM x_settings WHERE so_name_vc = 'matomo_importer_token' AND so_id_pk <> :id")->execute(array(':id' => $first));
        }
        return $keep;
    }

    /**
     * Get the Matomo address on the panel's domain.
     *
     * @return string The URL, ending with a slash.
     */
    static function Url()
    {
        if (sys_versions::IsWindows()) {
            // (Windows: the panel's own site is plain HTTP on apache_port; HTTPS only comes with the mail part)
            $port = (int) ctrl_options::GetSystemOption('apache_port');
            return 'http://' . ctrl_options::GetSystemOption('sentora_domain') . ($port > 0 && $port !== 80 ? ':' . $port : '') . '/etc/apps/matomo/';
        }
        return 'https://' . ctrl_options::GetSystemOption('sentora_domain') . '/etc/apps/matomo/';
    }

    /**
     * Get the Matomo login name of a panel account.
     *
     * @param string $username The panel username.
     * @return string
     */
    static function Login($username)
    {
        return 'sentora_' . $username;
    }

    /**
     * List an account's domains with their Matomo site and source.
     *
     * Includes the panel's own domain for the panel owner.
     *
     * @global db_driver $zdbh The panel's database connection.
     * @param int $uid The account ID.
     * @return array<int, array<string, mixed>> One row per domain: 'domain' (string), 'idsite' (int, 0 while not set up), 'source' ('log' or 'js').
     */
    static function Domains($uid)
    {
        global $zdbh;
        self::Ensure();
        $list = array();
        $panel = ctrl_statsdomains::PanelRowFor($uid);
        if ($panel) {
            $list[] = $panel['vh_name_vc'];
        }
        $sql = $zdbh->prepare("SELECT vh_name_vc FROM x_vhosts WHERE vh_acc_fk = :uid AND vh_deleted_ts IS NULL AND vh_type_in IN (1, 2) ORDER BY vh_name_vc");
        $sql->execute(array(':uid' => (int) $uid));
        while ($row = $sql->fetch()) {
            $list[] = $row['vh_name_vc'];
        }
        $out = array();
        $q = $zdbh->prepare("SELECT ms_idsite_in, ms_source_vc FROM x_matomo_sites WHERE ms_domain_vc = :d AND ms_acc_fk = :uid AND ms_deleted_in = 0");
        foreach ($list as $domain) {
            $q->execute(array(':d' => $domain, ':uid' => (int) $uid));
            $r = $q->fetch();
            $out[] = array('domain' => $domain, 'idsite' => $r ? (int) $r['ms_idsite_in'] : 0, 'source' => $r ? $r['ms_source_vc'] : 'log');
        }
        return $out;
    }

    /**
     * Get the Matomo token of an account's view-only user.
     *
     * @global db_driver $zdbh The panel's database connection.
     * @param int $uid The account ID.
     * @return string|false The token, or false when there is none (or it looks wrong).
     */
    static function Token($uid)
    {
        global $zdbh;
        self::Ensure();
        $sql = $zdbh->prepare("SELECT mu_token_vc FROM x_matomo_users WHERE mu_acc_fk = :uid");
        $sql->execute(array(':uid' => (int) $uid));
        $t = $sql->fetchColumn();
        return ($t && preg_match('/^[0-9a-f]{32,64}$/', $t)) ? $t : false;
    }

    /**
     * Build Matomo's JavaScript tracking snippet for a site.
     *
     * @param int $idsite The Matomo site ID.
     * @return string The HTML snippet.
     */
    static function TrackingCode($idsite)
    {
        $u = self::Url();
        return "<!-- Matomo -->\n<script>\n  var _paq = window._paq = window._paq || [];\n  _paq.push(['trackPageView']);\n  _paq.push(['enableLinkTracking']);\n"
            . "  (function() {\n    var u=\"" . $u . "\";\n    _paq.push(['setTrackerUrl', u+'matomo.php']);\n    _paq.push(['setSiteId', '" . (int) $idsite . "']);\n"
            . "    var d=document, g=d.createElement('script'), s=d.getElementsByTagName('script')[0];\n    g.async=true; g.src=u+'matomo.js'; s.parentNode.insertBefore(g,s);\n  })();\n</script>\n<!-- End Matomo Code -->";
    }

    /**
     * The addresses the panel is opened on, in Matomo's trusted hosts (config.ini.php, [General]
     * trusted_hosts[]): the panel's domain, the server's own IP addresses and its IP setting
     * (server_ip), 127.0.0.1 and localhost. Matomo shows a warning and refuses to log in on any
     * other address. Only missing ones are added: entries already there (the administrator's own)
     * stay. Run by the daemon, so a new address or domain follows within 5 minutes.
     *
     * @param string[]|null $want Optional. The addresses (for testing; default: worked out here).
     * @param string|null $file Optional. Matomo's config file (for testing).
     * @return string[] The addresses added (empty when none were missing or the file can not be changed).
     */
    static function TrustHosts($want = null, $file = null)
    {
        $file = $file === null ? self::AppDir() . 'config/config.ini.php' : $file;
        if ($want === null) {
            $want = array(ctrl_statsdomains::PanelDomain(), ctrl_options::GetSystemOption('server_ip'), '127.0.0.1', 'localhost');
            if (class_exists('sys_serverip')) {
                $want = array_merge($want, sys_serverip::Own());
            }
        }
        $c = @file_get_contents($file);
        if (!is_string($c) || is_link($file) || !preg_match('/^\[General\][ \t]*$/m', $c, $m, PREG_OFFSET_CAPTURE)) {
            return array();
        }
        // the [General] section: from its heading to the next one
        $start = $m[0][1];
        $end = preg_match('/^\[[^\]]+\][ \t]*$/m', $c, $n, PREG_OFFSET_CAPTURE, $start + strlen($m[0][0])) ? $n[0][1] : strlen($c);
        $sec = substr($c, $start, $end - $start);
        preg_match_all('/^\s*trusted_hosts\[\]\s*=\s*"([^"]*)"/m', $sec, $have);
        $have = array_map('strtolower', $have[1]);
        $add = array();
        foreach ($want as $h) {
            $h = strtolower(trim((string) $h));
            // (a host name or an IPv4 address, nothing that could break the file)
            if ($h !== '' && preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $h) && !in_array($h, $have, true) && !in_array($h, $add, true)) {
                $add[] = $h;
            }
        }
        if (!$add) {
            return array();
        }
        $lines = '';
        foreach ($add as $h) {
            $lines .= 'trusted_hosts[] = "' . $h . '"' . "\n";
        }
        // after the last trusted host there, else right under the heading
        if (preg_match_all('/^\s*trusted_hosts\[\]\s*=.*$/m', $sec, $t, PREG_OFFSET_CAPTURE)) {
            $last = end($t[0]);
            $at = $start + $last[1] + strlen($last[0]) + 1;
        } else {
            $at = $start + strlen($m[0][0]) + 1;
        }
        $at = min($at, strlen($c));
        $new = substr($c, 0, $at) . (substr($c, $at - 1, 1) === "\n" || $at === 0 ? '' : "\n") . $lines . substr($c, $at);
        $tmp = $file . '.sentora-tmp';
        @unlink($tmp);
        $um = umask(0077);   // (the file holds Matomo's database password)
        $f = @fopen($tmp, 'x');
        umask($um);
        if (!$f) {
            return array();
        }
        fwrite($f, $new);
        fclose($f);
        $st = @stat($file);
        if ($st) {
            @chmod($tmp, $st['mode'] & 0777);
            @chown($tmp, $st['uid']);
            @chgrp($tmp, $st['gid']);
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return array();
        }
        return $add;
    }

    /**
     * Whether Sentora's sync plugin is switched on in Matomo's config.
     *
     * @return bool
     */
    static function PluginActive()
    {
        $c = (string) @file_get_contents(self::AppDir() . 'config/config.ini.php');
        return (bool) preg_match('/^\s*Plugins\[\]\s*=\s*"SentoraSync"/m', $c);
    }

    /**
     * Matomo's own settings the panel needs, as the setup does them (sentora-matomo-setup and the
     * installers): Sentora's sync plugin on, framed pages (the panel shows Matomo in a frame),
     * reports built by the hourly job, no calls home. Run when the plugin is off: servers set up
     * by an installer whose PHP command did not exist on that system never got them.
     *
     * @return string[] The steps that failed (empty when all worked).
     */
    static function SetUp()
    {
        $failed = array();
        foreach (array(
            array('plugin:activate', 'SentoraSync'),
            array('config:set', '--section=General', '--key=enable_framed_pages', '--value=1'),
            array('config:set', '--section=General', '--key=enable_browser_archiving_triggering', '--value=0'),
            array('config:set', '--section=General', '--key=enable_load_data_infile', '--value=0'),
            array('config:set', '--section=General', '--key=enable_internet_features', '--value=0'),
            array('plugin:deactivate', 'ProfessionalServices', 'Marketplace', 'Tour', 'Feedback'),
        ) as $step) {
            list($rc, $out) = self::Console($step);
            if ($rc !== 0 && $step[0] !== 'plugin:deactivate') {
                $failed[] = implode(' ', $step);
            }
        }
        return $failed;
    }

    /**
     * Run Matomo's console as the panel user (with the system PHP: setting php_cli).
     *
     * @param string[] $args The command and its arguments.
     * @return array{0: int, 1: string} Exit code and output.
     */
    static function Console($args)
    {
        if (sys_versions::IsWindows()) {
            // (Windows: as the daemon itself, SYSTEM, with its own PHP; the files Matomo writes take its folders' rights)
            $cmd = 'cd /d "' . rtrim(str_replace('/', '\\', self::AppDir()), '\\') . '" && "' . PHP_BINARY . '" console';
            foreach ($args as $a) {
                $cmd .= ' "' . str_replace('"', '', (string) $a) . '"';
            }
            exec($cmd . ' 2>&1', $out, $rc);
            return array($rc, implode("\n", $out));
        }
        $cmd = 'cd ' . escapeshellarg(self::AppDir()) . ' && setpriv --reuid=sentora --regid=sentora --init-groups --reset-env ' . escapeshellarg(sys_platform::Get('php_cli', array('v' => sys_phpversions::DefaultVersion()))) . ' console';
        foreach ($args as $a) {
            $cmd .= ' ' . escapeshellarg($a);
        }
        exec($cmd . ' 2>&1', $out, $rc);
        return array($rc, implode("\n", $out));
    }

}

?>
