<?php
/**
 * Domains hook (OnDaemonRun), Windows only: the websites' Apache settings, folders and a gentle restart when the panel
 * asked (sys_winvhosts). Nothing on Linux, where Apache Config writes the vhosts.
 *
 * @package Sentora
 * @license GPL-3.0 https://www.gnu.org/licenses/gpl-3.0.html
 *
 * Written by RusTus, 2026-11-24; quotas 2026-12-05
 *
 * Written by RusTus, 2026-12-05
 */
if (sys_versions::IsWindows()) {
    // (the panel's own certificate from Sencrypt, as the server's: panel, webmail and mail)
    foreach (sys_winvhosts::PanelCert() as $winvhostsLine) {
        echo $winvhostsLine . fs_filehandler::NewLine();
    }
    // (an account that went over its disk or bandwidth quota, or back under it: its sites change)
    foreach (sys_winvhosts::QuotaTrigger() as $winvhostsLine) {
        echo $winvhostsLine . fs_filehandler::NewLine();
    }
    foreach (sys_winvhosts::Run() as $winvhostsLine) {
        echo $winvhostsLine . fs_filehandler::NewLine();
    }
}
