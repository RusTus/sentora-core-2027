<?php

/**
 * Server Monitor module: controller.
 *
 * @package Sentora
 * @license GPL-3.0 https://www.gnu.org/licenses/gpl-3.0.html
 *
 * Written by RusTus, 2026-11-25
 */

/**
 * Server Monitor (Server Admin): a live dashboard of the server itself. The page
 * (assets/monitor.js) polls code/stats.php, which reads the kernel's figures; the Hardening card
 * (assets/hardening.js) reads code/hardening.php, the last report of sentora-post-install-check.
 */
class module_controller extends ctrl_module
{

    /**
     * Template value <@ Assets @>: the module's assets folder.
     *
     * @return string The relative path 'modules/server_monitor/assets/'.
     */
    static function getAssets()
    {
        return 'modules/server_monitor/assets/';
    }

    /**
     * Whether the signed-in account is an administrator.
     *
     * @return bool
     */
    static function Admin()
    {
        $u = ctrl_users::GetUserDetail();
        return is_array($u) && (int) $u['usergroupid'] === 1;
    }

    /**
     * Whether the Hardening card is shown (<% if Hardening %>): on every system (Windows has its own checks,
     * bin/sentora-hardening-win.php).
     *
     * @return bool
     */
    static function getHardening()
    {
        return true;
    }

    /**
     * Template value <@ HardeningIntro @>: what the check looks at, on this system.
     *
     * @return string The HTML.
     */
    static function getHardeningIntro()
    {
        $t = sys_versions::IsWindows()
            ? 'Sentora\'s own check of this server: Windows Firewall, listening ports, Remote Desktop and file sharing, accounts and passwords, updates, antivirus and time, TLS and the panel, backups. OK counts 1 point, a warning half, a failure none.'
            : 'Sentora\'s own check of this server: services, SELinux or AppArmor, file permissions, accounts, SSH, the kernel, TLS, mail, DNS and the database. OK counts 1 point, a warning half, a failure none.';
        return htmlspecialchars(ui_language::translate($t), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Template value <@ HardeningForm @>: the "Run the check now" button (a form with the panel's
     * protection against forged requests).
     *
     * @return string The HTML.
     */
    static function getHardeningForm()
    {
        if (!self::Admin()) {
            return '';
        }
        return '<form method="post" action="./?module=server_monitor&amp;action=HardeningCheck" class="smh-run">'
            . '<button type="submit">' . htmlspecialchars(ui_language::translate('Run the check now'), ENT_QUOTES, 'UTF-8') . '</button>'
            . runtime_csfr::Token() . '</form>';
    }

    /**
     * Action: ask root to run the check now (zsudo hardening-check, through its queue; on Windows a request file
     * the daemon, run at once through zsudo, picks up); the card shows "checking" until the new report is there.
     *
     * @return void
     */
    static function doHardeningCheck()
    {
        runtime_csfr::Protect();
        if (!self::Admin()) {
            return;
        }
        if (sys_versions::IsWindows()) {
            if (@touch('/var/lib/sentora/tmp/hardening-request')) {
                $_SESSION['sm_hard_asked'] = time();
                sys_winphp::Soon();
            }
            header('Location: ./?module=server_monitor#sm-hard');
            exit;
        }
        $zsudo = (string) ctrl_options::GetSystemOption('zsudo');
        if ($zsudo !== '' && sys_versions::CanRun($zsudo) && function_exists('exec')) {
            $out = array();
            exec(escapeshellcmd($zsudo) . ' hardening-check 2>&1', $out, $rc);
            if ((int) $rc === 0) {
                $_SESSION['sm_hard_asked'] = time();
            }
        }
        header('Location: ./?module=server_monitor#sm-hard');
        exit;
    }

}

?>
