<?php

/*
    Copyright 2009-2026 Edward L. Platt <ed@elplatt.com>
    Copyright 2013-2026 Chris Murray <chris.f.murray@hotmail.co.uk>
    
    This file is part of the Seltzer CRM Project
    sync.php - Synchronise the LDAP directory from the command line
    
    This module will allow the creation, editing & deletion of user accounts
    on a hackerspace's LDAP server when the accounts are added, edited or
    deleted on seltzer
    
    Seltzer is free software: you can redistribute it and/or modify
    it under the terms of the GNU General Public License as published by
    the Free Software Foundation, either version 3 of the License, or
    any later version.
    
    Seltzer is distributed in the hope that it will be useful,
    but WITHOUT ANY WARRANTY; without even the implied warranty of
    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
    GNU General Public License for more details.
    
    You should have received a copy of the GNU General Public License
    along with Seltzer.  If not, see <http://www.gnu.org/licenses/>.
*/

// Run daily from cron so memberships that start or end by date take effect:
//   15 3 * * * www-data php /path/to/crm/modules/ldap/sync.php
// Prints what changed and any errors; exits 1 if there were errors.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ob_start();
if (!isset($_SERVER['SERVER_NAME'])) {
    $_SERVER['SERVER_NAME'] = 'localhost';
}
if (!isset($_SERVER['REQUEST_URI'])) {
    $_SERVER['REQUEST_URI'] = '/';
}
$crm_root = dirname(__FILE__, 3);
chdir($crm_root);
require_once('include/crm.inc.php');
$_SESSION['errorList'] = array();
$_SESSION['messageList'] = array();
if (!in_array('ldap', module_list())) {
    ob_end_clean();
    fwrite(STDERR, "The ldap module is not enabled in config.inc.php\n");
    exit(1);
}
$counts = ldap_sync_all();
ob_end_clean();
foreach ($_SESSION['messageList'] as $message) {
    echo strip_tags($message), "\n";
}
echo "LDAP synchronised: $counts[users] account(s), $counts[groups] group(s), $counts[removed] removed\n";
foreach ($_SESSION['errorList'] as $error) {
    fwrite(STDERR, html_entity_decode(strip_tags($error), ENT_QUOTES) . "\n");
}
exit(empty($_SESSION['errorList']) ? 0 : 1);
