<?php

/**
 * Mailboxes on Windows (Stalwart): the panel's pages write the same mail database as on Linux (mailserver_db,
 * sentora_postfix: its domain and mailbox tables, through mailserver_php = postfix.php), and the daemon (SYSTEM) brings
 * Stalwart's domains and accounts in line with it through Stalwart's own API, as the administrator whose password only
 * root's jobs can read (configs/stalwart/admin.txt). The mailbox's SHA-512 crypt hash is Stalwart's secret as it is (no
 * plain password is kept anywhere); a mailbox switched off has signing in, receiving and sending switched off by Stalwart's
 * own permissions (its password kept, as with active = 0 on Linux). Only
 * the accounts the panel made (listed in its state file) are changed or removed: mailboxes added with mailuser.ps1 are
 * left alone. Aliases and distribution lists come from the same database's alias table: an address that delivers to one of
 * the panel's mailboxes becomes an alias of that Stalwart account, any other address with its recipients a Stalwart
 * mailing list (only the lists the panel made are changed or removed). Forwarders (a mailbox's own row with outside
 * addresses) become a Sieve script on the mailbox. A mailbox's size (its quota, in MB) is its Stalwart disk quota. Mail
 * Config's Windows settings (webmail, ActiveSync, Stalwart's limits) are applied by ApplyConfig. Nothing here runs on Linux.
 *
 * @package Sentora
 * @license GPL-3.0 https://www.gnu.org/licenses/gpl-3.0.html
 *
 * Written by RusTus, 2026-11-28
 */
class sys_winmail
{
    /** What was last sent for each mailbox, and which accounts the panel made (root's jobs only). */
    const STATE = '/var/lib/sentora/phpaccounts/mail-state.json';

    /** @var array{0: string, 1: string}|null The administrator for this run. */
    private static $admin = null;

    /** @var string|null Stalwart's account id for its own API. */
    private static $acct = null;

    /** @var string What Stalwart said about the last call it refused. */
    public static $why = '';

    /**
     * Stalwart's API (mail_api; the installer's: https://127.0.0.1:8443, this server only).
     *
     * @return string
     */
    static function Base()
    {
        $b = rtrim((string) ctrl_options::GetSystemOption('mail_api'), '/');
        return preg_match('#^https://(127\.0\.0\.1|localhost)(:[0-9]{1,5})?$#', $b) ? $b : 'https://127.0.0.1:8443';
    }

    /**
     * Stalwart's administrator, from the file the installer writes (mail_admin; root's jobs only).
     *
     * @return array{0: string, 1: string}|null
     */
    static function Admin()
    {
        $f = (string) ctrl_options::GetSystemOption('mail_admin');
        if ($f === '') {
            $f = dirname(dirname((string) ctrl_options::GetSystemOption('apache_vhost'))) . '/stalwart/admin.txt';
        }
        $s = is_file($f) ? (string) @file_get_contents($f) : '';
        $u = preg_match('/^user=(.+)$/m', $s, $m) ? trim($m[1]) : '';
        $p = preg_match('/^password=(.+)$/m', $s, $m) ? trim($m[1]) : '';
        return ($u !== '' && $p !== '') ? array($u, $p) : null;
    }

    /**
     * One HTTPS request to Stalwart on this server (its certificate is the server's own, so it is not checked: the
     * address is always the loopback one).
     *
     * @param string $path
     * @param string|null $body JSON.
     * @return array{0: int, 1: mixed}
     */
    static function Http($path, $body = null)
    {
        $h = curl_init(self::Base() . $path);
        $opt = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERPWD => self::$admin[0] . ':' . self::$admin[1],
            CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0);
        if ($body !== null) {
            $opt[CURLOPT_POST] = true;
            $opt[CURLOPT_POSTFIELDS] = $body;
            $opt[CURLOPT_HTTPHEADER] = array('Content-Type: application/json; charset=utf-8');
        }
        curl_setopt_array($h, $opt);
        $raw = (string) curl_exec($h);
        $code = (int) curl_getinfo($h, CURLINFO_HTTP_CODE);
        unset($h);   // (curl_close() is deprecated in PHP 8.5)
        return array($code, json_decode($raw, true));
    }

    /**
     * One call of Stalwart's management API (JMAP, urn:stalwart:jmap).
     *
     * @param string $method Like x:Account/get.
     * @param array<string, mixed> $args
     * @return array<string, mixed>|null The answer, or null when it was refused.
     */
    static function Call($method, $args)
    {
        $args['accountId'] = self::$acct;
        $body = json_encode(array('using' => array('urn:ietf:params:jmap:core', 'urn:stalwart:jmap'), 'methodCalls' => array(array($method, (object) $args, 'c0'))));
        list($code, $r) = self::Http('/jmap/', $body);
        if ($code !== 200 || !isset($r['methodResponses'][0]) || $r['methodResponses'][0][0] === 'error') {
            self::$why = substr($code . ' ' . json_encode(isset($r['methodResponses'][0][1]) ? $r['methodResponses'][0][1] : $r), 0, 300);
            return null;
        }
        $x = (array) $r['methodResponses'][0][1];
        foreach (array('notCreated', 'notUpdated', 'notDestroyed') as $k) {
            if (!empty($x[$k])) {
                self::$why = substr(json_encode($x[$k]), 0, 300);
                return null;
            }
        }
        return $x;
    }

    /**
     * Stalwart's id of a domain, added when it is not there yet.
     *
     * @param string $domain
     * @param array<string, string> $doms Stalwart's domains (name => id), kept up to date.
     * @param string[] $out Lines for the daemon's log.
     * @return string|null
     */
    static function Domain($domain, &$doms, &$out)
    {
        if (isset($doms[$domain])) {
            return $doms[$domain];
        }
        $r = self::Call('x:Domain/set', array('create' => array('d' => array('name' => $domain))));
        if ($r === null || empty($r['created']['d']['id'])) {
            $out[] = 'Mail: Stalwart refused the domain ' . $domain . ': ' . self::$why;
            return null;
        }
        $doms[$domain] = (string) $r['created']['d']['id'];
        $out[] = 'Mail: domain ' . $domain . ' added';
        return $doms[$domain];
    }

    /** The name of the panel's Sieve script on a mailbox with a forwarder. */
    const FWD_SCRIPT = 'sentora-forward';

    /** SetForward's answer when the mailbox's owner has a script of their own switched on. */
    const OWN_SCRIPT = 'the mailbox has its own Sieve script switched on (its filters): it is not replaced';

    /**
     * The list address a forwarder to several addresses goes through (Stalwart redirects once per script).
     *
     * @param string $addr The mailbox.
     * @return string
     */
    static function ForwardList($addr)
    {
        return 'sentora-fwd-' . substr(hash('sha256', 'sentora-forward:' . $addr), 0, 12) . '@' . substr($addr, strpos($addr, '@') + 1);
    }

    /**
     * The Sieve script of a forwarder (the addresses were checked: no quotes or line breaks can be in them).
     *
     * @param string $addr The mailbox.
     * @param array{keep: bool, to: string[]} $f
     * @return string
     */
    static function ForwardScript($addr, $f)
    {
        return self::PanelScript($addr, $f, null);
    }

    /**
     * A mailbox's spam rules as Sieve (Mail > SpamAV's choices, and the server's "where spam goes" from SpamAV Admin), or
     * null when Stalwart's own handling does it (spam to Junk Mail). (No subject tag: Stalwart files the message as it came
     * even when the script changes its Subject with editheader; seen in the Windows test, 2026-12-05.)
     *
     * @param string $addr The mailbox.
     * @return array{need: string[], body: string, own: bool}|null own: from the owner's saved choices (else the server's).
     */
    static function SpamRules($addr)
    {
        $p = sys_spamav::Prefs($addr);
        $user = sys_spamav::On('sa_user_settings');
        $score = $user ? (string) $p['score'] : '';
        $action = $p['action'] !== '' ? (string) $p['action'] : (string) sys_spamav::Get('sa_default_action');
        $allow = $block = array();
        if ($user) {
            foreach (array('allow', 'block') as $k) {
                foreach (explode("\n", (string) $p[$k]) as $l) {
                    $l = trim($l);
                    if ($l !== '' && sys_spamav::ValidSenderPattern($l)) {
                        ${$k}[] = '"' . $l . '"';
                    }
                }
            }
        }
        if ($p['enabled'] && $score === '' && $action !== 'inbox' && !$p['delete_high'] && !$allow && !$block) {
            return null;
        }
        $n = "\r\n";
        if (!$p['enabled']) {
            return array('need' => array('fileinto'), 'body' => '# SpamAV: the spam filter is off for this mailbox' . $n . 'fileinto "INBOX";' . $n, 'own' => true);
        }
        $need = array('fileinto', 'mailbox');
        $b = '# SpamAV' . $n;
        if ($allow) {
            $b .= 'if address :all :matches "from" [' . implode(', ', $allow) . '] { fileinto "INBOX"; stop; }' . $n;
        }
        if ($block) {
            $b .= 'if address :all :matches "from" [' . implode(', ', $block) . '] { fileinto :create "Junk Mail"; stop; }' . $n;
        }
        $num = function ($at) {
            // the score's whole part, compared as a number (a negative score is never at or above)
            return 'allof(not string :matches "${score}" "-*", string :value "ge" :comparator "i;ascii-numeric" "${score}" "' . (int) $at . '")';
        };
        if ($score !== '' || $p['delete_high']) {
            $need = array_merge($need, array('variables', 'relational', 'comparator-i;ascii-numeric'));
            // (only the whole part: Stalwart's comparator does not read "6.10" as a number)
            $b .= 'set "score" "0";' . $n . 'if header :matches "X-Spam-Score" "*score=*.*" { set "score" "${2}"; }' . $n
                . 'elsif header :matches "X-Spam-Score" "*score=*" { set "score" "${2}"; }' . $n;
        }
        if ($p['delete_high']) {
            $b .= 'if ' . $num(15) . ' { discard; stop; }' . $n;
        }
        $spam = $score !== '' ? $num((int) $score) : 'header :matches "X-Spam-Status" "Yes*"';
        $b .= 'if ' . $spam . ' { ' . ($action === 'inbox' ? 'fileinto "INBOX";' : 'fileinto :create "Junk Mail";') . ' stop; }' . $n
            . 'fileinto "INBOX";' . $n;
        return array('need' => array_values(array_unique($need)), 'body' => $b, 'own' => (bool) $p['saved']);
    }

    /**
     * The panel's Sieve script of a mailbox: its forwarder and its spam choices (the addresses were checked: no quotes
     * or line breaks can be in them).
     *
     * @param string $addr The mailbox.
     * @param array{keep: bool, to: string[]}|null $f Its forwarder, or null.
     * @param array{need: string[], body: string}|null $spam Its spam rules (SpamRules), or null.
     * @return string|null Null when the mailbox needs no script.
     */
    static function PanelScript($addr, $f, $spam)
    {
        if ($f === null && $spam === null) {
            return null;
        }
        $n = "\r\n";
        $need = $spam !== null ? $spam['need'] : array();
        $body = '';
        if ($f !== null) {
            $to = count($f['to']) === 1 ? $f['to'][0] : self::ForwardList($addr);
            if ($f['keep']) {
                $need[] = 'copy';
                $body .= 'redirect :copy "' . $to . '";' . $n;
            } else {
                // (forwarded only: nothing is kept, so the spam rules below have nothing to file)
                $body .= 'redirect "' . $to . '";' . $n . ($spam !== null ? 'stop;' . $n : '');
            }
        }
        if ($spam !== null) {
            $body .= $spam['body'];
        }
        $need = array_values(array_unique($need));
        return '# Made by the Sentora panel (' . ($f !== null ? 'Forwarders' . ($spam !== null ? ', ' : '') : '') . ($spam !== null ? 'SpamAV' : '')
            . '): written over at the next change' . $n
            . ($need ? 'require ["' . implode('", "', $need) . '"];' . $n : '') . $body;
    }

    /**
     * One JMAP request with several calls (standard JMAP, here Blob and Sieve), as Stalwart's administrator.
     *
     * @param string[] $using
     * @param array<int, array> $calls
     * @return array<int, array>|null The method responses, or null when the request failed.
     */
    static function Jmap($using, $calls)
    {
        list($code, $r) = self::Http('/jmap/', json_encode(array('using' => $using, 'methodCalls' => $calls)));
        if ($code !== 200 || !isset($r['methodResponses']) || !is_array($r['methodResponses'])) {
            self::$why = substr($code . ' ' . json_encode($r), 0, 300);
            return null;
        }
        return $r['methodResponses'];
    }

    /**
     * Put a forwarder's script on a mailbox and switch it on, or (script null) switch it off and remove it. A script the
     * mailbox's owner made (their own filters) and switched on is never replaced.
     *
     * @param string $acctId The mailbox's Stalwart id (its JMAP account).
     * @param string|null $script
     * @return string '' when done, else why not.
     */
    static function SetForward($acctId, $script)
    {
        $sieve = array('urn:ietf:params:jmap:core', 'urn:ietf:params:jmap:sieve');
        $r = self::Jmap($sieve, array(array('SieveScript/get', (object) array('accountId' => $acctId), 'g')));
        if ($r === null || $r[0][0] !== 'SieveScript/get') {
            return 'Stalwart did not list its scripts (' . ($r === null ? self::$why : json_encode($r[0])) . ')';
        }
        $ours = null;
        $other = false;
        foreach ((array) (isset($r[0][1]['list']) ? $r[0][1]['list'] : array()) as $x) {
            if ((string) $x['name'] === self::FWD_SCRIPT) {
                $ours = $x;
            } elseif (!empty($x['isActive'])) {
                $other = true;
            }
        }
        if ($script === null) {
            if ($ours === null) {
                return '';
            }
            // (Stalwart deletes no active script: switched off first, in a call of its own, then deleted)
            $calls = array();
            if (!empty($ours['isActive'])) {
                $calls[] = array('SieveScript/set', (object) array('accountId' => $acctId, 'onSuccessDeactivateScript' => true), 'd');
            }
            $calls[] = array('SieveScript/set', (object) array('accountId' => $acctId, 'destroy' => array($ours['id'])), 's');
            $r = self::Jmap($sieve, $calls);
            $last = $r !== null ? $r[count($r) - 1] : null;
            return ($last !== null && $last[0] === 'SieveScript/set' && empty($last[1]['notDestroyed'])) ? '' : 'Stalwart refused (' . json_encode($r === null ? self::$why : $r) . ')';
        }
        if ($other) {
            return self::OWN_SCRIPT;
        }
        $set = array('accountId' => $acctId);
        if ($ours === null) {
            $set['create'] = (object) array('s' => array('name' => self::FWD_SCRIPT, 'blobId' => '#b'));
            $set['onSuccessActivateScript'] = '#s';
        } else {
            $set['update'] = (object) array($ours['id'] => array('blobId' => '#b'));
            $set['onSuccessActivateScript'] = $ours['id'];
        }
        $r = self::Jmap(array('urn:ietf:params:jmap:core', 'urn:ietf:params:jmap:blob', 'urn:ietf:params:jmap:sieve'), array(
            array('Blob/upload', (object) array('accountId' => $acctId, 'create' => (object) array('b' => array('data' => array(array('data:asText' => $script)), 'type' => 'application/sieve'))), 'u'),
            array('SieveScript/set', (object) $set, 's')));
        if ($r === null) {
            return 'Stalwart did not answer (' . self::$why . ')';
        }
        foreach ($r as $x) {
            if ($x[0] === 'error' || !empty($x[1]['notCreated']) || !empty($x[1]['notUpdated'])) {
                return 'Stalwart refused (' . substr(json_encode($x), 0, 300) . ')';
            }
        }
        return '';
    }

    /**
     * The daemon's part: Stalwart's domains and the panel's mailboxes in line with the mail database.
     *
     * @return string[] Lines for the daemon's log.
     */
    static function Sync()
    {
        global $zdbh;
        $out = array();
        if (!sys_versions::IsWindows()) {
            return $out;
        }
        $db = (string) ctrl_options::GetSystemOption('mailserver_db');
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $db)) {
            return $out;
        }
        try {
            $boxes = $zdbh->query("SELECT username, password, active, quota FROM `" . $db . "`.mailbox")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            return array('Mail: no mail database ' . $db);
        }
        if ($boxes === false) {
            return array('Mail: no mail database ' . $db);
        }
        $state = is_file(self::STATE) ? (array) json_decode((string) @file_get_contents(self::STATE), true) : array();
        $mine = isset($state['mine']) ? (array) $state['mine'] : array();
        $want = array();
        foreach ($boxes as $b) {
            $a = strtolower((string) $b['username']);
            if (!preg_match('/^([a-z0-9][a-z0-9._-]{0,63})@(([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62})$/', $a)) {
                continue;
            }
            $hash = preg_replace('/^\{SHA512-CRYPT\}/', '', (string) $b['password']);
            // (its size, in MB as on Linux, where Dovecot reads it: 0 is no limit)
            $want[$a] = array('hash' => strpos($hash, '$6$') === 0 ? $hash : '', 'on' => (int) $b['active'] === 1, 'mb' => max(0, min(1048576, (int) $b['quota'])));
        }
        $aliasesFor = array();
        $lists = array();
        $fwds = array();
        $re = '/^([a-z0-9][a-z0-9._+-]{0,63})@(([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62})$/';
        try {
            $rows = $zdbh->query("SELECT address, goto, active FROM `" . $db . "`.alias")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            $rows = array();
        }
        foreach ((array) $rows as $row) {
            $addr = strtolower(trim((string) $row['address']));
            if ((int) $row['active'] !== 1 || !preg_match($re, $addr)) {
                continue;
            }
            $to = array();
            foreach (explode(',', strtolower((string) $row['goto'])) as $g) {
                $g = trim($g);
                if ($g !== '' && preg_match($re, $g)) {
                    $to[$g] = true;
                }
            }
            $to = array_keys($to);
            sort($to);
            if (isset($want[$addr])) {
                // a forwarder (Forwarders page): the mailbox's own address in goto keeps a copy
                $dest = array_values(array_diff($to, array($addr)));
                if ($dest) {
                    $fwds[$addr] = array('keep' => in_array($addr, $to, true), 'to' => $dest);
                    if (count($dest) > 1) {
                        // (Stalwart lets a script redirect once: more addresses go through a list of the panel's)
                        $lists[self::ForwardList($addr)] = $dest;
                    }
                }
                continue;
            }
            if (count($to) === 1 && isset($want[$to[0]])) {
                $aliasesFor[$to[0]][] = $addr;
            } elseif ($to) {
                $lists[$addr] = $to;
            }
        }
        $lmine = isset($state['lists']) ? (array) $state['lists'] : array();
        if (!$want && !$mine && !$lists && !$lmine) {
            return $out;
        }
        $why = self::Connect();
        if ($why !== '') {
            return array($why);
        }
        $doms = array();
        $r = self::Call('x:Domain/get', array('properties' => array('name')));
        foreach ((array) (isset($r['list']) ? $r['list'] : array()) as $d) {
            $doms[strtolower((string) $d['name'])] = (string) $d['id'];
        }
        $accts = array();
        $r = self::Call('x:Account/get', array('properties' => array('name', 'emailAddress')));
        if ($r === null) {
            return array('Mail: Stalwart did not list its accounts: nothing changed');
        }
        foreach ((array) (isset($r['list']) ? $r['list'] : array()) as $x) {
            if (!empty($x['emailAddress'])) {
                $accts[strtolower((string) $x['emailAddress'])] = (string) $x['id'];
            }
        }
        $sums = isset($state['sums']) ? (array) $state['sums'] : array();
        $made = $changed = $gone = 0;
        foreach ($want as $a => $w) {
            list($local, $domain) = explode('@', $a, 2);
            if ($w['hash'] === '') {
                $out[] = 'Mail: ' . $a . ' has no password the panel can pass on yet (reset it on the Mailboxes page)';
                continue;
            }
            // (the crypt hash alone, which Stalwart keeps as it is; switched off: signing in, receiving and sending
            // switched off by Stalwart's own permissions, the password kept, as Dovecot/Postfix do with active = 0)
            $secrets = array($w['hash']);
            $perm = $w['on'] ? array('@type' => 'Inherit')
                : array('@type' => 'Merge', 'enabledPermissions' => (object) array(), 'disabledPermissions' => (object) array('authenticate' => true, 'emailReceive' => true, 'emailSend' => true));
            if (isset($accts[$a]) && !isset($mine[$a])) {
                continue;   // (made with mailuser.ps1: not the panel's)
            }
            // its aliases (an object keyed by position, as Stalwart writes them)
            $al = isset($aliasesFor[$a]) ? $aliasesFor[$a] : array();
            sort($al);
            $amap = array();
            foreach ($al as $x) {
                list($an, $ad) = explode('@', $x, 2);
                $adId = self::Domain($ad, $doms, $out);
                if ($adId !== null) {
                    $amap[(string) count($amap)] = array('name' => $an, 'domainId' => $adId);
                }
            }
            $amap = (object) $amap;
            $quotas = (object) ($w['mb'] > 0 ? array('maxDiskQuota' => $w['mb'] * 1048576) : array());
            $sum = hash('sha256', $w['hash'] . '|' . ($w['on'] ? 1 : 0) . '|' . implode(',', $al) . '|' . $w['mb']);
            if (!isset($accts[$a])) {
                if (self::Domain($domain, $doms, $out) === null) {
                    continue;
                }
                $r = null;
                $whys = array();
                foreach ($secrets as $secret) {
                    $r = self::Call('x:Account/set', array('create' => array('u' => array('@type' => 'User', 'name' => $local, 'domainId' => $doms[$domain],
                        'credentials' => (object) array('0' => array('@type' => 'Password', 'secret' => $secret)), 'permissions' => $perm, 'aliases' => $amap, 'quotas' => $quotas))));
                    if ($r !== null && !empty($r['created']['u']['id'])) {
                        break;
                    }
                    $whys[] = self::$why;
                    $r = null;
                }
                if ($r === null) {
                    $out[] = 'Mail: Stalwart refused the mailbox ' . $a . ': ' . implode(' | ', $whys);
                    continue;
                }
                $mine[$a] = true;
                $sums[$a] = $sum;
                $made++;
            } elseif (!isset($sums[$a]) || $sums[$a] !== $sum) {
                $r = null;
                $whys = array();
                foreach ($secrets as $secret) {
                    $r = self::Call('x:Account/set', array('update' => (object) array($accts[$a] => array('credentials' => (object) array('0' => array('@type' => 'Password', 'secret' => $secret)), 'permissions' => $perm, 'aliases' => $amap, 'quotas' => $quotas))));
                    if ($r !== null) {
                        break;
                    }
                    $whys[] = self::$why;
                }
                if ($r === null) {
                    $out[] = 'Mail: Stalwart refused the change of ' . $a . ': ' . implode(' | ', $whys);
                    continue;
                }
                $sums[$a] = $sum;
                $changed++;
            }
        }
        foreach (array_keys($mine) as $a) {
            if (!isset($want[$a])) {
                if (isset($accts[$a]) && self::Call('x:Account/set', array('destroy' => array($accts[$a]))) === null) {
                    $out[] = 'Mail: Stalwart refused to remove ' . $a . ': ' . self::$why;
                    continue;
                }
                unset($mine[$a], $sums[$a]);
                $gone++;
            }
        }
        // distribution lists: Stalwart mailing lists, only the ones the panel made
        $lmade = $lchanged = $lgone = 0;
        if ($lists || $lmine) {
            $have = array();
            $r = self::Call('x:MailingList/get', array('properties' => array('name', 'emailAddress')));
            if ($r === null) {
                $out[] = 'Mail: Stalwart did not list its mailing lists: ' . self::$why;
            } else {
                foreach ((array) (isset($r['list']) ? $r['list'] : array()) as $x) {
                    if (!empty($x['emailAddress'])) {
                        $have[strtolower((string) $x['emailAddress'])] = (string) $x['id'];
                    }
                }
                foreach ($lists as $addr => $to) {
                    $sum = hash('sha256', implode(',', $to));
                    if (isset($have[$addr]) && !isset($lmine[$addr])) {
                        continue;   // (not the panel's)
                    }
                    if (isset($accts[$addr]) || isset($want[$addr])) {
                        continue;   // (an address is a mailbox or a list, never both)
                    }
                    $rcpt = (object) array_fill_keys($to, true);
                    if (!isset($have[$addr])) {
                        list($ln, $ld) = explode('@', $addr, 2);
                        $ldId = self::Domain($ld, $doms, $out);
                        if ($ldId === null) {
                            continue;
                        }
                        $r = self::Call('x:MailingList/set', array('create' => array('l' => array('name' => $ln, 'domainId' => $ldId, 'recipients' => $rcpt))));
                        if ($r === null || empty($r['created']['l']['id'])) {
                            $out[] = 'Mail: Stalwart refused the list ' . $addr . ': ' . self::$why;
                            continue;
                        }
                        $lmade++;
                    } elseif ($lmine[$addr] !== $sum) {
                        if (self::Call('x:MailingList/set', array('update' => (object) array($have[$addr] => array('recipients' => $rcpt)))) === null) {
                            $out[] = 'Mail: Stalwart refused the change of the list ' . $addr . ': ' . self::$why;
                            continue;
                        }
                        $lchanged++;
                    }
                    $lmine[$addr] = $sum;
                }
                foreach (array_keys($lmine) as $addr) {
                    if (!isset($lists[$addr])) {
                        if (isset($have[$addr]) && self::Call('x:MailingList/set', array('destroy' => array($have[$addr]))) === null) {
                            $out[] = 'Mail: Stalwart refused to remove the list ' . $addr . ': ' . self::$why;
                            continue;
                        }
                        unset($lmine[$addr]);
                        $lgone++;
                    }
                }
            }
        }
        // forwarders and spam choices (Mail > SpamAV): one Sieve script on the mailbox (its own JMAP account, which
        // Stalwart's administrator may manage)
        $fstate = isset($state['fwd']) ? (array) $state['fwd'] : array();
        $spam = array();
        try {
            sys_spamav::Ensure();
            // (every mailbox: the server's "where spam goes" counts for those whose owner chose nothing)
            foreach (array_keys($want) as $a) {
                if (($r = self::SpamRules($a)) !== null) {
                    $spam[$a] = $r;
                }
            }
        } catch (Exception $e) {
            $out[] = 'Mail: the spam choices were not read: ' . $e->getMessage();
            $spam = null;
        }
        $fnew = array();
        $fset = $fgone = 0;
        foreach (array_unique(array_merge(array_keys($fwds), array_keys((array) $spam), array_keys($fstate))) as $addr) {
            if (!isset($accts[$addr]) || !isset($mine[$addr])) {
                continue;   // (only the panel's mailboxes; a new one gets its script at the next run)
            }
            if ($spam === null && isset($fstate[$addr])) {
                $fnew[$addr] = $fstate[$addr];   // (not known this run: left as it is)
                continue;
            }
            $script = self::PanelScript($addr, isset($fwds[$addr]) ? $fwds[$addr] : null, isset($spam[$addr]) ? $spam[$addr] : null);
            $sum = $script === null ? null : hash('sha256', $script);
            if ($sum !== null && isset($fstate[$addr]) && $fstate[$addr] === $sum) {
                $fnew[$addr] = $sum;
                continue;
            }
            $why = self::SetForward($accts[$addr], $script);
            if ($why !== '' && $why === self::OWN_SCRIPT && !isset($fwds[$addr]) && isset($spam[$addr]) && !$spam[$addr]['own']) {
                continue;   // (only the server's spam settings, and the owner keeps filters of their own: left alone, not logged)
            }
            if ($why !== '') {
                $out[] = 'Mail: the filter (forwarder, spam choices) of ' . $addr . ' was not ' . ($script === null ? 'removed' : 'set') . ': ' . $why;
                if (isset($fstate[$addr])) {
                    $fnew[$addr] = $fstate[$addr];
                }
                continue;
            }
            if ($script === null) {
                $fgone++;
            } else {
                $fnew[$addr] = $sum;
                $fset++;
            }
        }
        if ($fset || $fgone) {
            $out[] = 'Mail: mailbox filters (forwarders, spam choices) set ' . $fset . ', removed ' . $fgone;
        }
        if ($lmade || $lchanged || $lgone) {
            $out[] = 'Mail: Stalwart lists made ' . $lmade . ', changed ' . $lchanged . ', removed ' . $lgone;
        }
        $new = array('mine' => $mine, 'sums' => $sums, 'lists' => $lmine, 'fwd' => $fnew);
        if ($new != $state) {
            if (!is_dir(dirname(self::STATE))) {
                @mkdir(dirname(self::STATE), 0700, true);
            }
            @file_put_contents(self::STATE, json_encode($new));
        }
        if ($made || $changed || $gone) {
            $out[] = 'Mail: Stalwart mailboxes made ' . $made . ', changed ' . $changed . ', removed ' . $gone . ' (' . count($want) . ' in the panel)';
        }
        return $out;
    }

    /**
     * Sign in to Stalwart's API for this run.
     *
     * @return string '' when Stalwart answers, else the line for the daemon's log.
     */
    static function Connect()
    {
        self::$admin = self::Admin();
        if (self::$admin === null) {
            return 'Mail: no Stalwart administrator in its settings file';
        }
        list($code, $s) = self::Http('/jmap/session');
        self::$acct = ($code === 200 && isset($s['primaryAccounts']['urn:stalwart:jmap'])) ? (string) $s['primaryAccounts']['urn:stalwart:jmap'] : null;
        return self::$acct === null ? 'Mail: Stalwart does not answer (' . $code . '): nothing changed' : '';
    }

    /**
     * The mail each domain holds on Windows, for the disk quota (Linux adds up /var/sentora/vmail/<domain>/): Stalwart
     * keeps all mail in one store, so each mailbox's own figure is asked for (JMAP Quota/get, RFC 9425, in the
     * mailbox's own JMAP account, which the administrator may read), the largest "octets" figure of each mailbox.
     *
     * @return array<string, int>|null Domain => bytes; null when Stalwart could not be asked (self::$why says why).
     */
    static function UsedByDomain()
    {
        $why = self::Connect();
        if ($why !== '') {
            self::$why = $why;
            return null;
        }
        $r = self::Call('x:Account/get', array('properties' => array('name', 'emailAddress')));
        if ($r === null) {
            return null;
        }
        $boxes = array();
        foreach ((array) (isset($r['list']) ? $r['list'] : array()) as $x) {
            $a = strtolower((string) (isset($x['emailAddress']) ? $x['emailAddress'] : ''));
            if (strpos($a, '@') !== false && isset($x['id'])) {
                $boxes[(string) $x['id']] = substr($a, strpos($a, '@') + 1);
            }
        }
        $used = array();
        $asked = $answered = 0;
        $using = array('urn:ietf:params:jmap:core', 'urn:ietf:params:jmap:quota');
        // (50 mailboxes per request: one call each)
        foreach (array_chunk($boxes, 50, true) as $part) {
            $calls = array();
            foreach (array_keys($part) as $i => $id) {
                $calls[] = array('Quota/get', (object) array('accountId' => (string) $id), 'q' . $i);
            }
            $resp = self::Jmap($using, $calls);
            if ($resp === null) {
                return null;
            }
            $ids = array_keys($part);
            $asked += count($ids);
            foreach ($resp as $one) {
                if (is_array($one) && $one[0] === 'error') {
                    self::$why = 'Stalwart refused Quota/get (' . substr(json_encode($one[1]), 0, 200) . ')';
                }
                if (!is_array($one) || $one[0] !== 'Quota/get' || !preg_match('/^q([0-9]+)$/', (string) $one[2], $m) || !isset($ids[(int) $m[1]])) {
                    continue;
                }
                $n = 0;
                foreach ((array) (isset($one[1]['list']) ? $one[1]['list'] : array()) as $q) {
                    if (isset($q['used']) && (!isset($q['resourceType']) || $q['resourceType'] === 'octets')) {
                        $n = max($n, (int) $q['used']);
                    }
                }
                $d = $part[$ids[(int) $m[1]]];
                $used[$d] = (isset($used[$d]) ? $used[$d] : 0) + $n;
                $answered++;
            }
        }
        return ($asked > 0 && $answered === 0) ? null : $used;
    }

    /**
     * One request to a Stalwart on this server with the given sign-in (the restore talks to two: the live one and the
     * backup's copy).
     *
     * @param array{0: string, 1: string, 2: string} $c Address (http(s)://127.0.0.1:port), user, password.
     * @param string $path
     * @param string|null $body
     * @param string $type The body's type.
     * @param bool $raw The answer as it is (a message), not JSON.
     * @return mixed The answer (null when it failed; self::$why says why).
     */
    static function Req($c, $path, $body = null, $type = 'application/json; charset=utf-8', $raw = false)
    {
        $h = curl_init($c[0] . $path);
        $opt = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300, CURLOPT_USERPWD => $c[1] . ':' . $c[2],
            CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0);
        if ($body !== null) {
            $opt[CURLOPT_POST] = true;
            $opt[CURLOPT_POSTFIELDS] = $body;
            $opt[CURLOPT_HTTPHEADER] = array('Content-Type: ' . $type);
        }
        curl_setopt_array($h, $opt);
        $out = curl_exec($h);
        $code = (int) curl_getinfo($h, CURLINFO_HTTP_CODE);
        unset($h);
        if ($out === false || $code < 200 || $code > 299) {
            self::$why = $code . ' ' . substr((string) $out, 0, 200);
            return null;
        }
        return $raw ? (string) $out : json_decode((string) $out, true);
    }

    /**
     * JMAP calls on a Stalwart with the given sign-in.
     *
     * @param array{0: string, 1: string, 2: string} $c
     * @param array<int, array> $calls
     * @return array<int, array>|null The method responses; null when the request failed or a call was refused.
     */
    static function JmapTo($c, $calls)
    {
        $r = self::Req($c, '/jmap/', json_encode(array('using' => array('urn:ietf:params:jmap:core', 'urn:ietf:params:jmap:mail', 'urn:stalwart:jmap'), 'methodCalls' => $calls)));
        if (!is_array($r) || !isset($r['methodResponses']) || !is_array($r['methodResponses'])) {
            return null;
        }
        foreach ($r['methodResponses'] as $x) {
            if ($x[0] === 'error' || !empty($x[1]['notCreated'])) {
                self::$why = substr(json_encode($x), 0, 300);
                return null;
            }
        }
        return $r['methodResponses'];
    }

    /**
     * Restore of one account's mail on Windows: the messages its mailboxes had in a copy of Stalwart's store (run by the
     * restore in recovery mode on 127.0.0.1) that they do not have now are put back, with their folders, flags and
     * date. Nothing is removed or changed: a message is known by its Message-ID (else its date and size), wherever it is
     * now, so mail the owner has moved since is not put back twice. A folder the mailbox no longer has is made again.
     *
     * @param array{0: string, 1: string, 2: string} $from The copy's Stalwart: address, user, password.
     * @param array{0: string, 1: string, 2: string} $to This server's Stalwart.
     * @param string[] $addrs The account's mailboxes.
     * @param callable|null $tick Told (address, messages looked at) now and then.
     * @return array{0: int, 1: string[]} Messages put back; problems.
     */
    static function RestoreFrom($from, $to, $addrs, $tick = null)
    {
        $put = 0;
        $problems = array();
        $ids = array();
        foreach (array('from' => $from, 'to' => $to) as $side => $c) {
            $r = self::JmapTo($c, array(array('x:Account/get', (object) array('properties' => array('emailAddress')), 'a')));
            if ($r === null) {
                return array(0, array(($side === 'from' ? 'the backup\'s mail store' : 'the mail server') . ' did not answer (' . self::$why . ')'));
            }
            $ids[$side] = array();
            foreach ((array) (isset($r[0][1]['list']) ? $r[0][1]['list'] : array()) as $x) {
                if (!empty($x['emailAddress']) && isset($x['id'])) {
                    $ids[$side][strtolower((string) $x['emailAddress'])] = (string) $x['id'];
                }
            }
        }
        // (a message's own key: its Message-ID, else when it came and its size)
        $key = function ($e) {
            return !empty($e['messageId'][0]) ? 'm:' . $e['messageId'][0] : 'r:' . (isset($e['receivedAt']) ? $e['receivedAt'] : '') . '|' . (isset($e['size']) ? $e['size'] : '');
        };
        // (each folder's place: its role, else its path of names)
        $paths = function ($list) {
            $by = array();
            foreach ($list as $m) {
                $by[(string) $m['id']] = $m;
            }
            $out = array();
            foreach ($by as $id => $m) {
                $p = array();
                for ($x = $m, $n = 0; $x !== null && $n < 20; $n++) {
                    array_unshift($p, (string) $x['name']);
                    $x = (!empty($x['parentId']) && isset($by[$x['parentId']])) ? $by[$x['parentId']] : null;
                }
                $out[$id] = !empty($m['role']) ? 'role:' . $m['role'] : 'path:' . implode('/', $p);
            }
            return $out;
        };
        foreach ($addrs as $addr) {
            $addr = strtolower((string) $addr);
            if (!isset($ids['from'][$addr])) {
                $problems[] = $addr . ' is not in the backup';
                continue;
            }
            if (!isset($ids['to'][$addr])) {
                $problems[] = $addr . ' is not on the mail server yet (the daemon makes it within 5 minutes; then restore again)';
                continue;
            }
            $fa = $ids['from'][$addr];
            $ta = $ids['to'][$addr];
            $props = array('name', 'role', 'parentId');
            $rf = self::JmapTo($from, array(array('Mailbox/get', (object) array('accountId' => $fa, 'properties' => $props), 'm')));
            $rt = self::JmapTo($to, array(array('Mailbox/get', (object) array('accountId' => $ta, 'properties' => $props), 'm')));
            if ($rf === null || $rt === null) {
                $problems[] = $addr . ': its folders could not be read (' . self::$why . ')';
                continue;
            }
            $fl = (array) $rf[0][1]['list'];
            $fp = $paths($fl);
            $tp = array_flip($paths((array) $rt[0][1]['list']));
            // the folders it no longer has, made again (parents first)
            $map = array();
            $byId = array();
            foreach ($fl as $m) {
                $byId[(string) $m['id']] = $m;
            }
            uasort($fp, function ($a, $b) { return substr_count($a, '/') - substr_count($b, '/'); });
            foreach ($fp as $id => $p) {
                if (isset($tp[$p])) {
                    $map[$id] = $tp[$p];
                    continue;
                }
                $m = $byId[$id];
                $parent = (!empty($m['parentId']) && isset($map[$m['parentId']])) ? $map[$m['parentId']] : null;
                $r = self::JmapTo($to, array(array('Mailbox/set', (object) array('accountId' => $ta, 'create' => (object) array('f' => array('name' => (string) $m['name'], 'parentId' => $parent))), 's')));
                if ($r === null || empty($r[0][1]['created']['f']['id'])) {
                    $problems[] = $addr . ': the folder ' . substr($p, 5) . ' could not be made (' . self::$why . ')';
                    continue;
                }
                $map[$id] = (string) $r[0][1]['created']['f']['id'];
                $tp[$p] = $map[$id];
            }
            $inbox = isset($tp['role:inbox']) ? $tp['role:inbox'] : null;
            // what it has now
            $have = array();
            $page = function ($c, $acct, $at, $props) {
                return self::JmapTo($c, array(
                    array('Email/query', (object) array('accountId' => $acct, 'position' => $at, 'limit' => 200), 'q'),
                    array('Email/get', (object) array('accountId' => $acct, '#ids' => array('resultOf' => 'q', 'name' => 'Email/query', 'path' => '/ids'), 'properties' => $props), 'g')));
            };
            for ($at = 0; ; $at += 200) {
                $r = $page($to, $ta, $at, array('messageId', 'receivedAt', 'size'));
                if ($r === null) {
                    $problems[] = $addr . ': its messages could not be read (' . self::$why . ')';
                    continue 2;
                }
                foreach ((array) $r[1][1]['list'] as $e) {
                    $have[$key($e)] = true;
                }
                if (count((array) $r[0][1]['ids']) < 200) {
                    break;
                }
            }
            // the copy's messages, the missing ones put back
            $failed = 0;
            $seen = 0;
            for ($at = 0; ; $at += 200) {
                $r = $page($from, $fa, $at, array('messageId', 'receivedAt', 'size', 'mailboxIds', 'keywords', 'blobId'));
                if ($r === null) {
                    $problems[] = $addr . ': the backup\'s messages could not be read (' . self::$why . ')';
                    break;
                }
                foreach ((array) $r[1][1]['list'] as $e) {
                    $seen++;
                    $k = $key($e);
                    if (isset($have[$k]) || empty($e['blobId'])) {
                        continue;
                    }
                    $boxes = array();
                    foreach (array_keys((array) $e['mailboxIds']) as $b) {
                        if (isset($map[$b])) {
                            $boxes[$map[$b]] = true;
                        }
                    }
                    if (!$boxes && $inbox !== null) {
                        $boxes[$inbox] = true;
                    }
                    $kw = array();
                    foreach (array_keys((array) (isset($e['keywords']) ? $e['keywords'] : array())) as $w) {
                        if (preg_match('/^\$?[A-Za-z0-9_.-]{1,64}$/', (string) $w)) {
                            $kw[(string) $w] = true;
                        }
                    }
                    $msg = self::Req($from, '/jmap/download/' . rawurlencode($fa) . '/' . rawurlencode((string) $e['blobId']) . '/m.eml', null, '', true);
                    $up = $msg !== null ? self::Req($to, '/jmap/upload/' . rawurlencode($ta) . '/', $msg, 'message/rfc822') : null;
                    $imp = (is_array($up) && !empty($up['blobId'])) ? self::JmapTo($to, array(array('Email/import', (object) array('accountId' => $ta, 'emails' => (object) array('e' => array(
                        'blobId' => (string) $up['blobId'], 'mailboxIds' => (object) $boxes, 'keywords' => (object) $kw, 'receivedAt' => (string) $e['receivedAt']))), 'i'))) : null;
                    if ($imp === null) {
                        if (++$failed <= 3) {
                            $problems[] = $addr . ': a message could not be put back (' . self::$why . ')';
                        }
                        continue;
                    }
                    $have[$k] = true;
                    $put++;
                }
                if ($tick !== null) {
                    $tick($addr, $seen);
                }
                if (count((array) $r[0][1]['ids']) < 200) {
                    break;
                }
            }
            if ($failed > 3) {
                $problems[] = $addr . ': ' . ($failed - 3) . ' more messages could not be put back';
            }
        }
        return array($put, $problems);
    }

    /** What Mail Config last applied on Windows (root's jobs only). */
    const CONFIG_STATE = '/var/lib/sentora/phpaccounts/mail-config.json';

    /**
     * Mail Config's own settings on Windows (Linux's are SOGo's): name => array(label, default, help). The defaults are
     * what Roundcube and Stalwart do by themselves, so adding them changes nothing.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    static function ConfigSettings()
    {
        return array(
            'webmail_language' => array('Webmail: language', 'auto', 'For users who have not chosen one (auto: the browser\'s).'),
            'webmail_timezone' => array('Webmail: time zone', 'auto', 'For users who have not chosen one (auto: the browser\'s).'),
            'webmail_refresh' => array('Webmail: check for new mail', '60', 'How often the mail list looks for new mail, in seconds.'),
            'webmail_max_message_mb' => array('Webmail: largest message to send', '100', 'With its attachments.'),
            'webmail_session_minutes' => array('Webmail: log out after', '10', 'Without activity.'),
            'mail_activesync' => array('ActiveSync', 'true', 'Phones, tablets and Outlook sync mail, calendars and contacts.'),
            'mail_max_message_mb' => array('Largest message', '100', 'The largest message the mail server takes, with its attachments.'),
            'mail_ban_logins' => array('Wrong passwords before a block', '100', 'From one address in a day.'),
        );
    }

    /**
     * Adds Mail Config's Windows settings to x_settings when they are missing (a panel installed before them).
     *
     * @return void
     */
    static function EnsureSettings()
    {
        global $zdbh;
        if (!sys_versions::IsWindows()) {
            return;
        }
        $have = array();
        foreach ($zdbh->query("SELECT so_name_vc FROM x_settings WHERE so_module_vc = 'Mail Config'")->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $have[(string) $n] = true;
        }
        $q = null;
        foreach (self::ConfigSettings() as $name => $x) {
            if (isset($have[$name])) {
                continue;
            }
            if ($q === null) {
                $q = $zdbh->prepare("INSERT INTO x_settings (so_name_vc, so_cleanname_vc, so_value_tx, so_defvalues_tx, so_desc_tx, so_module_vc, so_usereditable_en)
                    SELECT :n, :c, :v, NULL, :d, 'Mail Config', 'true' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM x_settings WHERE so_name_vc = :n2)");
            }
            $q->execute(array(':n' => $name, ':c' => $x[0], ':v' => $x[1], ':d' => $x[2], ':n2' => $name));
        }
    }

    /**
     * A Mail Config setting, checked: a whole number in range, else its default.
     *
     * @param string $name
     * @param int $min
     * @param int $max
     * @return int
     */
    static function ConfigInt($name, $min, $max)
    {
        $all = self::ConfigSettings();
        $v = trim((string) ctrl_options::GetSystemOption($name));
        $v = preg_match('/^\d{1,9}$/', $v) ? (int) $v : (int) $all[$name][1];
        return max($min, min($max, $v));
    }

    /**
     * The webmail's languages Mail Config offers (Roundcube's names).
     *
     * @return array<string, string>
     */
    static function WebmailLanguages()
    {
        return array('auto' => 'The browser\'s', 'en_US' => 'English (US)', 'en_GB' => 'English (UK)', 'fr_FR' => 'French', 'de_DE' => 'German',
            'es_ES' => 'Spanish', 'es_AR' => 'Spanish (Argentina)', 'it_IT' => 'Italian', 'nl_NL' => 'Dutch', 'pt_BR' => 'Portuguese (Brazil)',
            'pt_PT' => 'Portuguese', 'pl_PL' => 'Polish', 'sv_SE' => 'Swedish', 'da_DK' => 'Danish', 'nb_NO' => 'Norwegian (Bokmål)', 'fi_FI' => 'Finnish',
            'cs_CZ' => 'Czech', 'ru_RU' => 'Russian', 'uk_UA' => 'Ukrainian', 'ja_JP' => 'Japanese', 'zh_CN' => 'Chinese (China)', 'hu_HU' => 'Hungarian',
            'tr_TR' => 'Turkish', 'ca_ES' => 'Catalan');
    }

    /**
     * The daemon's part of Mail Config on Windows (SYSTEM): the webmail's settings (a file of the panel's that Roundcube's
     * own settings read, webmail_panel_conf), ActiveSync on or off (a file of the panel's in the mail site of Apache,
     * mail_apache_conf, tested before Apache restarts), and Stalwart's largest message and login block (through its API,
     * only when the panel's value changed, so a change made in Stalwart's own admin pages stays until the panel's changes).
     *
     * @return string[] Lines for the daemon's log.
     */
    static function ApplyConfig()
    {
        $out = array();
        if (!sys_versions::IsWindows()) {
            return $out;
        }
        self::EnsureSettings();
        // the webmail: written in place (the installer made the file and let Apache read it)
        $rc = (string) ctrl_options::GetSystemOption('webmail_panel_conf');
        if ($rc !== '' && is_file($rc)) {
            $lang = (string) ctrl_options::GetSystemOption('webmail_language');
            $tz = (string) ctrl_options::GetSystemOption('webmail_timezone');
            $cfg = array();
            if ($lang !== 'auto' && array_key_exists($lang, self::WebmailLanguages())) {
                $cfg['language'] = $lang;
            }
            $cfg['timezone'] = in_array($tz, timezone_identifiers_list(), true) ? $tz : 'auto';
            $cfg['refresh_interval'] = self::ConfigInt('webmail_refresh', 0, 3600);
            $cfg['max_message_size'] = self::ConfigInt('webmail_max_message_mb', 1, 2048) . 'M';
            $cfg['session_lifetime'] = self::ConfigInt('webmail_session_minutes', 1, 1440);
            $text = "<?php\n// Made by the panel's daemon from Admin > Mail Config: change the values there (this file is written again).\n";
            foreach ($cfg as $k => $v) {
                $text .= '$config[' . var_export($k, true) . '] = ' . var_export($v, true) . ";\n";
            }
            if ((string) @file_get_contents($rc) !== $text) {
                $out[] = @file_put_contents($rc, $text) === strlen($text) ? 'Mail Config: webmail settings written' : 'Mail Config: could not write ' . $rc;
            }
        }
        // ActiveSync: only Z-Push's address is closed when it is off
        $ap = (string) ctrl_options::GetSystemOption('mail_apache_conf');
        if ($ap !== '' && is_dir(dirname($ap))) {
            $on = strtolower(trim((string) ctrl_options::GetSystemOption('mail_activesync'))) !== 'false';
            $text = "# Made by the panel's daemon from Admin > Mail Config: change it there (this file is written again).\n"
                . ($on ? "# ActiveSync is on.\n" : "# ActiveSync is off.\n<Location \"/Microsoft-Server-ActiveSync\">\n    Require all denied\n</Location>\n");
            $old = is_file($ap) ? (string) @file_get_contents($ap) : null;
            if ($old !== $text) {
                if (@file_put_contents($ap, $text) !== strlen($text)) {
                    $out[] = 'Mail Config: could not write ' . $ap;
                } elseif (($why = sys_winvhosts::Test()) !== '') {
                    if ($old === null) {
                        @unlink($ap);
                    } else {
                        @file_put_contents($ap, $old);
                    }
                    $out[] = 'Mail Config: Apache refused the ActiveSync switch, kept as it was: ' . $why;
                } else {
                    $out[] = 'Mail Config: ActiveSync ' . ($on ? 'on' : 'off') . ', Apache restarts: ' . sys_winvhosts::Restart();
                }
            }
        }
        // Stalwart: largest message (when it arrives and when it is saved by a mail program), wrong passwords before a block
        $mb = self::ConfigInt('mail_max_message_mb', 1, 2048);
        $ban = self::ConfigInt('mail_ban_logins', 0, 1000000);
        $want = array('mb' => $mb, 'ban' => $ban);
        $state = is_file(self::CONFIG_STATE) ? (array) json_decode((string) @file_get_contents(self::CONFIG_STATE), true) : array();
        $done = isset($state['stalwart']) ? (array) $state['stalwart'] : array();
        if ($done == $want) {
            return $out;
        }
        $why = self::Connect();
        if ($why !== '') {
            $out[] = $why;
            return $out;
        }
        $sets = array(
            array('x:MtaStageData', array('maxMessageSize' => array('else' => (string) ($mb * 1048576), 'match' => (object) array()))),
            array('x:Email', array('maxMessageSize' => $mb * 1048576)),
            array('x:Security', array('authBanRate' => $ban > 0 ? array('count' => $ban, 'period' => 86400000) : null)),
        );
        foreach ($sets as $x) {
            // (a settings object Stalwart has once, by the id "singleton")
            if (self::Call($x[0] . '/set', array('update' => (object) array('singleton' => $x[1]))) === null) {
                $out[] = 'Mail Config: Stalwart refused ' . $x[0] . ': ' . self::$why;
                return $out;
            }
        }
        $state['stalwart'] = $want;
        if (!is_dir(dirname(self::CONFIG_STATE))) {
            @mkdir(dirname(self::CONFIG_STATE), 0700, true);
        }
        @file_put_contents(self::CONFIG_STATE, json_encode($state));
        $out[] = 'Mail Config: Stalwart takes messages up to ' . $mb . ' MB, ' . ($ban > 0 ? 'blocks an address after ' . $ban . ' wrong passwords in a day' : 'never blocks for wrong passwords');
        return $out;
    }
}
