<?php

/**
 * SpamAV on Windows: the same Admin > SpamAV Admin settings (x_settings, module 'SpamAV Admin'), applied to what the Windows
 * installer sets up instead of Linux's milters. Mail reaches ClamAV through Stalwart's MTA hook: a page of this server's
 * Apache (apps/mailscan/scan.php, this server only, with a key) that asks clamd on 127.0.0.1:3310; spam is Stalwart's own
 * filter. The daemon (SYSTEM) writes:
 * - clamd.conf and freshclam.conf (clamd_conf, freshclam_conf): only the lines the settings name, the rest as the installer
 *   wrote them; ClamAV or FreshClam restarts when its file changed;
 * - the virus check's options (mailscan_options: on or off, what to do when ClamAV does not answer), read by scan.php;
 * - Stalwart's spam filter (x:SpamSettings: on or off, spam score, refuse score), through its API, when the panel's values
 *   changed (so a change made in Stalwart's own admin pages stays until the panel's changes);
 * - the status the page shows (spamav-status.json: services, signatures, versions), and the jobs asked for on the page
 *   (restart, signature update).
 * Website file scanning is Linux's (sys_filescan, Windows paths there). Not on Windows (yet): mailbox owners' own spam settings, the mail figures, senders lists.
 *
 * @package Sentora
 * @license GPL-3.0 https://www.gnu.org/licenses/gpl-3.0.html
 *
 * Written by RusTus, 2026-11-27
 */
class sys_winspamav
{
    /** What was last sent to Stalwart's spam filter (root's jobs only). */
    const STATE = '/var/lib/sentora/phpaccounts/spamav-stalwart.json';

    /**
     * The settings SpamAV Admin shows on Windows, with their defaults there where they differ from Linux's (what the
     * Windows installer set up, so adding them changes nothing).
     *
     * @return array<string, string|null> name => Windows default (null: Linux's).
     */
    static function Settings()
    {
        $clam = (string) ctrl_options::GetSystemOption('clamd_service') !== '' ? 'true' : 'false';
        return array(
            'clam_enabled' => $clam, 'clam_on_fail' => 'Defer', 'clam_max_file_size' => '64', 'clam_max_scan_size' => '200', 'clam_max_recursion' => null,
            'clam_max_files' => null, 'clam_scan_archive' => null, 'clam_scan_pdf' => null, 'clam_scan_ole2' => null, 'clam_block_macros' => null,
            'clam_scan_html' => null, 'clam_phishing_sigs' => null, 'clam_phishing_urls' => null, 'clam_heuristic' => null, 'clam_alert_encrypted' => null,
            'clam_db_checks' => null, 'clam_threads' => '8',
            'sa_enabled' => null, 'sa_required_score' => null, 'sa_reject_score' => '0', 'sa_subject_tag' => '', 'sa_default_action' => null,
            'sa_user_settings' => null,
            'sa_allow_from' => null, 'sa_block_from' => null,
            'fs_enabled' => null, 'fs_hour' => null, 'fs_full_day' => null, 'fs_max_file_size' => null, 'fs_backups' => null, 'fs_quarantine' => null,
            'fs_notify_owner' => null,
        );
    }

    /**
     * Linux's definitions cut down to the Windows ones, with the Windows defaults and texts.
     *
     * @param array<string, array<int, mixed>> $defs sys_spamav's definitions.
     * @return array<string, array<int, mixed>>
     */
    static function Definitions(array $defs)
    {
        $out = array();
        foreach (self::Settings() as $name => $def) {
            if (!isset($defs[$name])) {
                continue;
            }
            $d = $defs[$name];
            if ($def !== null) {
                $d[3] = $def;
            }
            $out[$name] = $d;
        }
        $out['clam_on_fail'][4] = 'Accept: mail is delivered unscanned. Try later: the sender\'s server is asked to try again later (the mail is not lost).';
        $out['sa_enabled'] = array('spamassassin', 'Check mail for spam', 'bool', $out['sa_enabled'][3], 'The mail server\'s own spam filter scores incoming mail; mail at or above the spam score goes to the Junk Mail folder.', null);
        $out['sa_required_score'][4] = 'Mail scoring this or more is spam. Lower catches more spam but also more good mail.';
        $out['sa_allow_from'][4] = 'Never spam, for every mailbox: one address or pattern per line (like *@partner.com). The mail server takes 100 off their score.';
        $out['sa_block_from'][4] = 'Always spam, for every mailbox: the mail server adds 100 to their score.';
        // (both through the panel's filter on each mailbox, sys_winmail::SpamRules: one its owner made in webmail is left alone)
        $out['sa_subject_tag'][4] = 'Put in front of the subject of spam (empty: subjects are left alone; the default here, as Stalwart marks spam in its headers).';
        $out['sa_default_action'][4] = 'For mailboxes whose owner has not chosen.';
        $out['sa_default_action'][5] = array('folder' => 'The Junk Mail folder', 'inbox' => 'The inbox, marked as spam');
        $out['sa_user_settings'][4] = 'In Mail > SpamAV: spam filter on or off, sensitivity, Junk Mail folder or inbox, allowed and blocked senders, for their own mailboxes (a filter on the mailbox; one the owner made and switched on in webmail is left alone).';
        return $out;
    }

    /**
     * This server's memory, from Server Monitor's figures (written by the SentoraStats service).
     *
     * @return int MB, 0 when unknown.
     */
    static function MemoryMB()
    {
        $j = @json_decode((string) @file_get_contents(sys_statedir::DIR . '/monitor/winstats.json'), true);
        return isset($j['mem']['total']) ? (int) round($j['mem']['total'] / 1048576) : 0;
    }

    /**
     * A service's state, asked of Windows (sc query).
     *
     * @param string $name
     * @return bool Running.
     */
    static function Running($name)
    {
        return self::State($name) === 'running';
    }

    /**
     * A service's state, asked of Windows (sc query).
     *
     * @param string $name
     * @return string 'running', 'stopped' (or starting, stopping) or 'missing' (not installed).
     */
    static function State($name)
    {
        if (!preg_match('/^[A-Za-z0-9 _.-]{1,60}$/', $name)) {
            return 'missing';
        }
        $o = array();
        exec('sc.exe query "' . $name . '" 2>&1', $o);
        $t = implode("\n", $o);
        if (preg_match('/STATE\s*:\s*4\s+RUNNING/', $t)) {
            return 'running';
        }
        return preg_match('/STATE\s*:/', $t) ? 'stopped' : 'missing';
    }

    /**
     * Restart a service (the daemon runs as SYSTEM).
     *
     * @param string $name
     * @return bool It runs again.
     */
    static function Restart($name)
    {
        if (!preg_match('/^[A-Za-z0-9 _.-]{1,60}$/', $name)) {
            return false;
        }
        $o = array();
        exec('powershell.exe -NoProfile -NonInteractive -Command "Restart-Service -Name \'' . $name . '\' -Force" 2>&1', $o);
        return self::Running($name);
    }

    /**
     * Set the lines a settings file of ClamAV's names, keeping all the others.
     *
     * @param string $text The file.
     * @param array<string, string> $set Directive => value.
     * @return string The file with them.
     */
    static function SetLines($text, array $set)
    {
        $text = str_replace("\r\n", "\n", $text);
        foreach ($set as $k => $v) {
            $line = $k . ' ' . $v;
            if (preg_match('/^' . preg_quote($k, '/') . '\s.*$/m', $text)) {
                $text = preg_replace('/^' . preg_quote($k, '/') . '\s.*$/m', $line, $text, 1);
            } else {
                $text = rtrim($text, "\n") . "\n" . $line . "\n";
            }
        }
        return str_replace("\n", "\r\n", rtrim($text, "\n") . "\n");
    }

    /**
     * Write a file when its text changed (in place, so its rights stay).
     *
     * @param string $file
     * @param string $text
     * @return bool|null True: written, false: unchanged, null: could not.
     */
    static function Put($file, $text)
    {
        // (the same lines with other line ends are the same file: the installer's may have either)
        if (is_file($file) && str_replace("\r\n", "\n", rtrim((string) @file_get_contents($file))) === str_replace("\r\n", "\n", rtrim($text))) {
            return false;
        }
        return @file_put_contents($file, $text) === strlen($text) ? true : null;
    }

    /**
     * The daemon's part (SYSTEM, every run).
     *
     * @return string[] Lines for the daemon's log.
     */
    static function Apply()
    {
        $out = array();
        if (!sys_versions::IsWindows()) {
            return $out;
        }
        sys_spamav::Ensure();
        $yn = function ($n) { return sys_spamav::On($n) ? 'yes' : 'no'; };
        $int = function ($n) { return (int) sys_spamav::Get($n); };
        $clamOn = sys_spamav::On('clam_enabled');
        $clamSvc = (string) ctrl_options::GetSystemOption('clamd_service');
        $freshSvc = (string) ctrl_options::GetSystemOption('freshclam_service');
        // (services the installer did not set up, as when ClamAV's list could not be downloaded, are left out)
        $clamSvc = ($clamSvc !== '' && self::State($clamSvc) !== 'missing') ? $clamSvc : '';
        $freshSvc = ($freshSvc !== '' && self::State($freshSvc) !== 'missing') ? $freshSvc : '';
        $clamConf = (string) ctrl_options::GetSystemOption('clamd_conf');
        $freshConf = (string) ctrl_options::GetSystemOption('freshclam_conf');
        // ClamAV's own settings
        if ($clamConf !== '' && is_file($clamConf)) {
            $old = (string) @file_get_contents($clamConf);
            $new = self::SetLines($old, array(
                'MaxFileSize' => $int('clam_max_file_size') . 'M', 'MaxScanSize' => $int('clam_max_scan_size') . 'M', 'MaxRecursion' => (string) $int('clam_max_recursion'),
                'MaxFiles' => (string) $int('clam_max_files'), 'MaxThreads' => (string) $int('clam_threads'), 'ScanArchive' => $yn('clam_scan_archive'),
                'ScanPDF' => $yn('clam_scan_pdf'), 'ScanOLE2' => $yn('clam_scan_ole2'), 'OLE2BlockMacros' => $yn('clam_block_macros'), 'ScanHTML' => $yn('clam_scan_html'),
                'PhishingSignatures' => $yn('clam_phishing_sigs'), 'PhishingScanURLs' => $yn('clam_phishing_urls'), 'HeuristicAlerts' => $yn('clam_heuristic'),
                'AlertEncrypted' => $yn('clam_alert_encrypted')));
            $r = self::Put($clamConf, $new);
            if ($r === null) {
                $out[] = 'SpamAV: could not write ' . $clamConf;
            } elseif ($r && $clamOn && $clamSvc !== '') {
                $out[] = 'SpamAV: ClamAV settings written, ClamAV ' . (self::Restart($clamSvc) ? 'restarted' : 'DID NOT START (see its log)');
            } elseif ($r) {
                $out[] = 'SpamAV: ClamAV settings written';
            }
        }
        if ($freshConf !== '' && is_file($freshConf)) {
            $r = self::Put($freshConf, self::SetLines((string) @file_get_contents($freshConf), array('Checks' => (string) $int('clam_db_checks'))));
            if ($r === null) {
                $out[] = 'SpamAV: could not write ' . $freshConf;
            } elseif ($r) {
                $out[] = 'SpamAV: signature checks ' . $int('clam_db_checks') . ' a day' . ($freshSvc !== '' && $clamOn ? ', FreshClam ' . (self::Restart($freshSvc) ? 'restarted' : 'DID NOT START') : '');
            }
        }
        // ClamAV runs only while it is switched on (it holds about 1.5 GB of memory)
        foreach (array($clamSvc, $freshSvc) as $svc) {
            if ($svc === '' || !preg_match('/^[A-Za-z0-9 _.-]{1,60}$/', $svc)) {
                continue;
            }
            $up = self::Running($svc);
            if ($up !== $clamOn) {
                exec('powershell.exe -NoProfile -NonInteractive -Command "' . ($clamOn ? 'Start' : 'Stop') . '-Service -Name \'' . $svc . '\'" 2>&1');
                $out[] = 'SpamAV: ' . $svc . ' ' . ($clamOn ? (self::Running($svc) ? 'started' : 'DID NOT START') : 'stopped (virus scanning is off)');
            }
        }
        // the mail virus check's options (scan.php reads them)
        $opt = (string) ctrl_options::GetSystemOption('mailscan_options');
        if ($opt !== '' && is_dir(dirname($opt))) {
            $r = self::Put($opt, json_encode(array('enabled' => $clamOn, 'on_fail' => sys_spamav::Get('clam_on_fail') === 'Accept' ? 'accept' : 'defer')));
            if ($r === null) {
                $out[] = 'SpamAV: could not write ' . $opt;
            } elseif ($r) {
                $out[] = 'SpamAV: mail virus check ' . ($clamOn ? 'on' : 'off');
            }
        }
        // Stalwart's spam filter
        $want = array('on' => sys_spamav::On('sa_enabled'), 'spam' => (float) sys_spamav::Get('sa_required_score'), 'reject' => (float) sys_spamav::Get('sa_reject_score'));
        $state = is_file(self::STATE) ? (array) json_decode((string) @file_get_contents(self::STATE), true) : array();
        if ((string) ctrl_options::GetSystemOption('mail_api') !== '' && (!isset($state['sent']) || $state['sent'] != $want)) {
            $why = sys_winmail::Connect();
            if ($why !== '') {
                $out[] = $why;
            } else {
                $set = array('enable' => $want['on'], 'scoreSpam' => $want['spam'], 'scoreReject' => $want['reject']);
                if (sys_winmail::Call('x:SpamSettings/set', array('update' => (object) array('singleton' => $set))) === null) {
                    $out[] = 'SpamAV: Stalwart refused its spam settings: ' . sys_winmail::$why;
                } else {
                    $state['sent'] = $want;
                    if (!is_dir(dirname(self::STATE))) {
                        @mkdir(dirname(self::STATE), 0700, true);
                    }
                    @file_put_contents(self::STATE, json_encode($state));
                    self::Reload($out);
                    $out[] = 'SpamAV: spam filter ' . ($want['on'] ? 'on, spam from ' . $want['spam'] . ($want['reject'] > 0 ? ', refused from ' . $want['reject'] : ', never refused') : 'off');
                }
            }
        }
        // the server-wide allowed and blocked senders: two rules of Stalwart's spam filter
        $lists = array('allow' => self::Patterns('sa_allow_from'), 'block' => self::Patterns('sa_block_from'));
        if ((string) ctrl_options::GetSystemOption('mail_api') !== '' && (!isset($state['lists']) || $state['lists'] != $lists)) {
            $why = sys_winmail::Connect();
            $why = $why !== '' ? $why : self::SenderRules($lists);
            if ($why !== '') {
                $out[] = 'SpamAV: the allowed and blocked senders were not set: ' . $why;
            } else {
                $state['lists'] = $lists;
                if (!is_dir(dirname(self::STATE))) {
                    @mkdir(dirname(self::STATE), 0700, true);
                }
                @file_put_contents(self::STATE, json_encode($state));
                self::Reload($out);
                $out[] = 'SpamAV: senders always allowed ' . count($lists['allow']) . ', always blocked ' . count($lists['block']);
            }
        }
        // the jobs asked for on the page
        $status = @json_decode((string) @file_get_contents(sys_spamav::STATUS), true);
        $status = is_array($status) ? $status : array();
        $req = @json_decode((string) @file_get_contents(sys_spamav::REQUEST), true);
        @unlink(sys_spamav::REQUEST);
        if (is_array($req) && isset($req['action'])) {
            $what = $req['action'] === 'signatures' ? 'Update virus signatures' : ($req['action'] === 'restart' ? 'Restart the scanners' : '');
            if ($what !== '') {
                $ok = false;
                $text = '';
                if ($req['action'] === 'restart') {
                    $ok = $clamSvc !== '' && self::Restart($clamSvc) && ($freshSvc === '' || self::Restart($freshSvc));
                    $text = $ok ? '' : 'Failed: a service did not start';
                } else {
                    $exe = (string) ctrl_options::GetSystemOption('freshclam_exe');
                    if ($exe !== '' && is_file($exe) && $freshConf !== '') {
                        $o = array();
                        exec('"' . str_replace('/', '\\', $exe) . '" --config-file="' . str_replace('/', '\\', $freshConf) . '" --stdout 2>&1', $o, $rc);
                        $ok = (int) $rc === 0 || (int) $rc === 1;
                        $text = substr(trim(implode(' ', array_slice($o, -2))), 0, 300);
                        if ($ok && $clamSvc !== '' && $clamOn) {
                            self::Restart($clamSvc);
                        }
                    } else {
                        $text = 'Failed: no freshclam_exe setting';
                    }
                }
                $status['last_request'] = array('what' => $what, 'by' => (string) ($req['by'] ?? ''), 'time' => time(), 'ok' => $ok, 'text' => $text);
                $out[] = 'SpamAV: ' . $what . ': ' . ($ok ? 'done' : $text);
            }
        }
        // the status the page shows
        $status['units'] = array();
        foreach (array($clamSvc, $freshSvc) as $s) {
            if ($s !== '') {
                $status['units'][$s] = self::Running($s);
            }
        }
        $status['units']['stalwart-spam'] = $want['on'];
        $db = rtrim((string) ctrl_options::GetSystemOption('clamav_db_dir'), '/\\');
        $status['sigs'] = array();
        foreach (array('daily', 'main') as $n) {
            foreach (array('.cld', '.cvd') as $ext) {
                $f = $db . '/' . $n . $ext;
                if ($db !== '' && is_file($f)) {
                    // (the header: ClamAV-VDB:build time:version:signatures:...)
                    $h = explode(':', (string) @file_get_contents($f, false, null, 0, 512));
                    $status['sigs'][$n] = array('version' => isset($h[2]) ? $h[2] : '?', 'built' => isset($h[1]) ? trim($h[1]) : '', 'signatures' => isset($h[3]) ? (int) $h[3] : 0);
                    break;
                }
            }
        }
        $status['have_sigs'] = !empty($status['sigs']);
        if (empty($status['versions_checked']) || time() - (int) $status['versions_checked'] > 86400) {
            $exe = (string) ctrl_options::GetSystemOption('clamd_exe');
            $o = array();
            if ($exe !== '' && is_file($exe)) {
                exec('"' . str_replace('/', '\\', $exe) . '" --version 2>&1', $o);
            }
            $status['versions'] = array('clamav' => preg_match('/ClamAV ([\d.]+)/', implode(' ', $o), $m) ? $m[1] : '', 'spamassassin' => '');
            $status['versions_checked'] = time();
        }
        $status['memory_mb'] = self::MemoryMB();
        // the figures: what Stalwart delivered (spam or not) and what the virus check refused
        // (a problem with the logs is reported, never stops the daemon's other jobs)
        try {
            $n = self::ReadMail();
        } catch (Throwable $e) {
            $n = 0;
            $out[] = 'SpamAV: the mail logs were not read: ' . $e->getMessage();
        }
        if ($n > 0) {
            $out[] = 'SpamAV: ' . $n . ' new spam / virus event(s) from the mail log';
        }
        $days = max(1, (int) sys_spamav::Get('spamav_keep_days'));
        global $zdbh;
        $zdbh->prepare("DELETE FROM x_spamav_events WHERE ev_ts < :t")->execute(array(':t' => time() - $days * 86400));
        $zdbh->prepare("DELETE FROM x_spamav_daily WHERE dd_day < :d")->execute(array(':d' => date('Y-m-d', time() - $days * 86400)));
        $status['parsed'] = time();
        $status['time'] = time();
        @file_put_contents(sys_spamav::STATUS, json_encode($status));
        return $out;
    }

    /**
     * Ask Stalwart to read its settings again (its spam filter keeps them in memory).
     *
     * @param string[] $out Lines for the daemon's log.
     * @return void
     */
    static function Reload(array &$out)
    {
        if (sys_winmail::Call('x:Action/set', array('create' => (object) array('a' => array('@type' => 'ReloadSettings')))) === null) {
            $out[] = 'SpamAV: Stalwart did not reload its settings (' . sys_winmail::$why . ')';
        }
    }

    /**
     * A sender list setting's patterns (checked when saved: letters, digits, . * ? _ + = - and one @).
     *
     * @param string $name
     * @return string[]
     */
    static function Patterns($name)
    {
        $out = array();
        foreach (preg_split('/[\r\n]+/', (string) sys_spamav::Get($name)) as $l) {
            $l = strtolower(trim($l));
            if ($l !== '' && sys_spamav::ValidSenderPattern($l)) {
                $out[] = $l;
            }
        }
        sort($out);
        return array_values(array_unique($out));
    }

    /**
     * Stalwart's expression for "the sender is one of these": each pattern as a regular expression (* any text, ? one
     * character; . and + taken as themselves, written as [.] and [+] so no backslash is needed), against the header From
     * and the envelope sender, case ignored.
     *
     * @param string[] $patterns
     * @return string
     */
    static function SenderExpr(array $patterns)
    {
        $re = implode('|', array_map(function ($p) {
            return strtr($p, array('.' => '[.]', '+' => '[+]', '*' => '.*', '?' => '.'));
        }, $patterns));
        return "matches('(?i)^(" . $re . ")$', from) || matches('(?i)^(" . $re . ")$', env_from)";
    }

    /**
     * Put the allowed and blocked senders into Stalwart's spam filter: a rule each (sentora_allow, sentora_block) that
     * tags the message, and the tags' scores (SENTORA_ALLOW -100, SENTORA_BLOCK +100). An empty list's rule goes.
     *
     * @param array{allow: string[], block: string[]} $lists
     * @return string '' when done, else why not.
     */
    static function SenderRules(array $lists)
    {
        $rules = sys_winmail::Call('x:SpamRule/get', array());
        $tags = sys_winmail::Call('x:SpamTag/get', array());
        if ($rules === null || $tags === null) {
            return 'Stalwart did not list its spam rules (' . sys_winmail::$why . ')';
        }
        $haveRule = array();
        foreach ((array) ($rules['list'] ?? array()) as $x) {
            if (isset($x['name'], $x['id'])) {
                $haveRule[(string) $x['name']] = (string) $x['id'];
            }
        }
        $haveTag = array();
        foreach ((array) ($tags['list'] ?? array()) as $x) {
            if (isset($x['tag'], $x['id'])) {
                $haveTag[strtoupper((string) $x['tag'])] = (string) $x['id'];
            }
        }
        foreach (array('allow' => -100, 'block' => 100) as $kind => $score) {
            $name = 'sentora_' . $kind;
            $tag = 'SENTORA_' . strtoupper($kind);
            if (!isset($haveTag[$tag]) && $lists[$kind]
                && sys_winmail::Call('x:SpamTag/set', array('create' => (object) array('t' => array('@type' => 'Score', 'tag' => $tag, 'score' => $score)))) === null) {
                return 'Stalwart refused the tag ' . $tag . ' (' . sys_winmail::$why . ')';
            }
            if (!$lists[$kind]) {
                if (isset($haveRule[$name]) && sys_winmail::Call('x:SpamRule/set', array('destroy' => array($haveRule[$name]))) === null) {
                    return 'Stalwart did not remove the rule ' . $name . ' (' . sys_winmail::$why . ')';
                }
                continue;
            }
            $rule = array('description' => 'Sentora (SpamAV Admin): senders always ' . ($kind === 'allow' ? 'allowed' : 'blocked') . '; written over by the panel',
                'enable' => true, 'priority' => 100,
                'condition' => array('match' => (object) array('0' => array('if' => self::SenderExpr($lists[$kind]), 'then' => "'" . $tag . "'")), 'else' => 'false'));
            // (Stalwart's lists of objects are maps keyed by their place: {"0": {...}}, as in maxMessageSize)
            $args = isset($haveRule[$name])
                ? array('update' => (object) array($haveRule[$name] => $rule))
                : array('create' => (object) array('r' => array_merge(array('@type' => 'Any', 'name' => $name), $rule)));
            if (sys_winmail::Call('x:SpamRule/set', $args) === null) {
                return 'Stalwart refused the rule ' . $name . ' (' . sys_winmail::$why . ')';
            }
        }
        return '';
    }

    /** Where the reading of the mail logs got to. */
    const MAILREAD = '/var/lib/sentora/phpaccounts/spamav-mailread.json';

    /**
     * Stalwart's log lines as SpamAV's events and counts. A delivery line ("message-ingest.spam" or ".ham") counts as
     * checked for each recipient; it is spam when Stalwart says so, or when it was filed into Junk Mail (mailbox id 2, as
     * Stalwart numbers a new account's folders: the panel's rules for blocked senders do that).
     *
     * @param string[] $lines
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, array<string, int>>} array(events, checked by day and mailbox).
     */
    static function ParseStalwart(array $lines)
    {
        $events = array();
        $scanned = array();
        foreach ($lines as $l) {
            if (strpos($l, 'message-ingest.') === false
                || !preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ) \S+ .*?\(message-ingest\.(spam|ham)\) .*?from = "([^"]*)", to = \[([^\]]*)\].*?mailboxId = \[([^\]]*)\]/', $l, $m)) {
                continue;
            }
            $ts = strtotime($m[1]);
            if ($ts === false) {
                continue;
            }
            $day = date('Y-m-d', $ts);
            $ids = array_map('trim', explode(',', $m[5]));
            $spam = $m[2] === 'spam' || $ids === array('2');
            preg_match_all('/"([^"\s]{1,254})"/', $m[4], $to);
            foreach (array_unique(array_map('strtolower', $to[1])) as $rcpt) {
                $scanned[$day][$rcpt] = isset($scanned[$day][$rcpt]) ? $scanned[$day][$rcpt] + 1 : 1;
                if ($spam) {
                    $events[] = array('ts' => $ts, 'mailbox' => $rcpt, 'sender' => strtolower($m[3]), 'kind' => 'spam', 'score' => '',
                        'detail' => $ids === array('2') ? 'Junk Mail' : '', 'action' => 'marked', 'direction' => 'in', 'subject' => '');
                }
            }
        }
        return array($events, $scanned);
    }

    /**
     * The virus check's refusals (mail-refused.log: "DATE refused: VIRUS from SENDER to A,B") as events.
     *
     * @param string[] $lines
     * @return array<int, array<string, mixed>>
     */
    static function ParseRefused(array $lines)
    {
        $events = array();
        foreach ($lines as $l) {
            if (!preg_match('/^(\S+) refused: (\S+) from (\S+)(?: to (\S*))?/', trim($l), $m) || ($ts = strtotime($m[1])) === false) {
                continue;
            }
            $sender = $m[3] === '?' ? '' : strtolower($m[3]);
            $to = isset($m[4]) && $m[4] !== '' ? array_unique(explode(',', strtolower($m[4]))) : array('');
            foreach ($to as $rcpt) {
                $events[] = array('ts' => $ts, 'mailbox' => $rcpt, 'sender' => $sender, 'kind' => 'virus', 'score' => '', 'detail' => substr($m[2], 0, 250),
                    'action' => 'rejected', 'direction' => ($rcpt !== '' && sys_spamav::AccountFor($rcpt) > 0) ? 'in' : 'out', 'subject' => '');
            }
        }
        return $events;
    }

    /**
     * The new lines of a log file since the last run (at most 8 MB at a time; whole lines only).
     *
     * @param string $file
     * @param int $pos Where the last run stopped; -1 for the end (the first run reads nothing old).
     * @return array{0: string[], 1: int} array(lines, new position).
     */
    static function NewLines($file, $pos)
    {
        $size = @filesize($file);
        if ($size === false) {
            return array(array(), 0);
        }
        if ($pos < 0 || $pos > $size) {
            return array(array(), $pos < 0 ? $size : 0);   // (first run: from now on; a shorter file: it was started again)
        }
        if ($pos === $size) {
            return array(array(), $pos);   // (nothing new; PHP 8 refuses to read 0 bytes)
        }
        $h = @fopen($file, 'rb');
        if (!$h) {
            return array(array(), $pos);
        }
        fseek($h, $pos);
        $data = (string) fread($h, (int) min($size - $pos, 8388608));
        fclose($h);
        $end = strrpos($data, "\n");
        if ($end === false) {
            return array(array(), $pos);
        }
        return array(preg_split('/\r?\n/', substr($data, 0, $end)), $pos + $end + 1);
    }

    /**
     * Read the new lines of Stalwart's log (stalwart.log.DATE in mail_log_dir) and of the virus check's refusals
     * (mail_refused_log) into the SpamAV tables (sys_spamav::Store).
     *
     * @return int The events stored.
     */
    static function ReadMail()
    {
        $dir = rtrim((string) ctrl_options::GetSystemOption('mail_log_dir'), '/\\');
        $ref = (string) ctrl_options::GetSystemOption('mail_refused_log');
        if ($dir === '' && $ref === '') {
            return 0;
        }
        $st = is_file(self::MAILREAD) ? (array) json_decode((string) @file_get_contents(self::MAILREAD), true) : array();
        $events = array();
        $scanned = array();
        if ($dir !== '' && is_dir($dir)) {
            $files = glob($dir . '/stalwart.log*');
            $files = $files ? $files : array();
            sort($files);   // (stalwart.log.YYYY-MM-DD: by name is by date)
            $newest = $files ? basename(end($files)) : '';
            $lines = array();
            $cur = isset($st['file']) ? (string) $st['file'] : '';
            $pos = isset($st['pos']) ? (int) $st['pos'] : -1;
            if ($cur !== '' && $cur !== $newest && is_file($dir . '/' . $cur)) {
                list($lines) = self::NewLines($dir . '/' . $cur, $pos);   // (the rest of yesterday's file)
                $pos = 0;
            } elseif ($cur !== $newest && $cur !== '') {
                $pos = 0;
            }
            if ($newest !== '') {
                list($more, $pos) = self::NewLines($dir . '/' . $newest, $pos);
                $lines = array_merge($lines, $more);
                $st['file'] = $newest;
                $st['pos'] = $pos;
            }
            list($events, $scanned) = self::ParseStalwart($lines);
        }
        if ($ref !== '') {
            list($rl, $st['refused']) = self::NewLines($ref, isset($st['refused']) ? (int) $st['refused'] : -1);
            $events = array_merge($events, self::ParseRefused($rl));
        }
        if ($events || $scanned) {
            sys_spamav::Store($events, $scanned, array());
        }
        if (!is_dir(dirname(self::MAILREAD))) {
            @mkdir(dirname(self::MAILREAD), 0700, true);
        }
        @file_put_contents(self::MAILREAD, json_encode($st));
        return count($events);
    }
}
