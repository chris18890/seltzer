<?php

/*
    Copyright 2009-2026 Edward L. Platt <ed@elplatt.com>
    Copyright 2013-2026 Chris Murray <chris.f.murray@hotmail.co.uk>
    
    This file is part of the Seltzer CRM Project
    ldap.inc.php - LDAP interface module
    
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

/**
 * @return This module's revision number.  Each new release should increment
 * this number.
 */
function ldap_revision () {
    return 2;
}

/**
 * @return An array of the permissions provided by this module.
 */
function ldap_permissions () {
    return array('ldap_sync');
}

/**
 * Install or upgrade this module.
 * @param $old_revision The last installed revision of this module, or 0 if the
 *   module has never been installed.
 */
function ldap_install ($old_revision = 0) {
    // Revision 1 installed nothing
    if ($old_revision < 2) {
        // Which directory entries the CRM manages. created = 1 if the CRM
        // created the entry (it may then delete it); 0 if it adopted an entry
        // that already existed (it is then only disabled, never deleted).
        crm_db_execute("
            CREATE TABLE IF NOT EXISTS `ldap_user` (
                `cid` mediumint(8) unsigned NOT NULL
                , `dn` varchar(1024) NOT NULL
                , `created` tinyint(1) NOT NULL DEFAULT 0
                , `password_set` tinyint(1) NOT NULL DEFAULT 0
                , PRIMARY KEY (`cid`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        crm_db_execute("
            CREATE TABLE IF NOT EXISTS `ldap_group` (
                `pid` mediumint(8) unsigned NOT NULL
                , `dn` varchar(1024) NOT NULL
                , `created` tinyint(1) NOT NULL DEFAULT 0
                , PRIMARY KEY (`pid`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        // Default permissions
        foreach (crm_db_select("SELECT `rid` FROM `role` WHERE `name`='webAdmin'") as $role) {
            crm_db_execute("
                INSERT IGNORE INTO `role_permission` (`rid`, `permission`) VALUES (?, 'ldap_sync')
            ", array((string)$role['rid']));
        }
    }
}

// Settings ////////////////////////////////////////////////////////////////////

/**
 * @param $name A setting name; $config_ldap_<name> in config.inc.php.
 * @param $default The value to use when the setting is not set.
 * @return The setting's value.
 */
function ldap_setting ($name, $default = '') {
    $var = "config_ldap_$name";
    return (isset($GLOBALS[$var]) && $GLOBALS[$var] !== '') ? $GLOBALS[$var] : $default;
}

/**
 * @return 'ad' for Active Directory or 'openldap' for OpenLDAP / Synology.
 */
function ldap_type () {
    return strtolower(ldap_setting('type', 'ad')) == 'openldap' ? 'openldap' : 'ad';
}

/**
 * @return The connection protocol, 'ldaps' or 'ldap' (with StartTLS).
 */
function ldap_protocol () {
    return strtolower(ldap_setting('protocol', 'ldaps')) == 'ldap' ? 'ldap' : 'ldaps';
}

/**
 * @return The LDAP server's URI.
 */
function ldap_uri () {
    $port = ldap_setting('port', ldap_protocol() == 'ldaps' ? '636' : '389');
    return ldap_protocol() . '://' . ldap_setting('host') . ':' . $port;
}

/**
 * @return The base DN.
 */
function ldap_base_dn () {
    return ldap_setting('base_dn');
}

/**
 * @return The container that member accounts are created in.
 */
function ldap_user_container () {
    return ldap_setting('user_ou', 'ou=Members') . ',' . ldap_base_dn();
}

/**
 * @return The container that plan groups are created in.
 */
function ldap_group_container () {
    return ldap_setting('group_ou', 'ou=Groups') . ',' . ldap_base_dn();
}

/**
 * @return How lapsed OpenLDAP accounts are disabled: 'shadow', 'ppolicy' or 'none'.
 */
function ldap_disable_method () {
    $method = strtolower(ldap_setting('disable', 'shadow'));
    return in_array($method, array('shadow', 'ppolicy', 'none')) ? $method : 'shadow';
}

/**
 * @return true if OpenLDAP accounts get posixAccount attributes.
 */
function ldap_posix () {
    return ldap_type() == 'openldap' && (bool)ldap_setting('posix', false);
}

/**
 * @return The AD userPrincipalName suffix: the configured one, or the domain
 *   made from the base DN's dc= parts.
 */
function ldap_upn_suffix () {
    $suffix = ldap_setting('upn_suffix');
    if ($suffix !== '') {
        return $suffix;
    }
    $parts = array();
    foreach (explode(',', ldap_base_dn()) as $rdn) {
        $pair = explode('=', trim($rdn), 2);
        if (count($pair) == 2 && strtolower(trim($pair[0])) == 'dc') {
            $parts[] = trim($pair[1]);
        }
    }
    return implode('.', $parts);
}

/**
 * @return true once the module's tables are installed (Upgrade has run).
 */
function ldap_ready () {
    static $ready = null;
    if ($ready === null) {
        $ready = module_get_schema_revision('ldap') >= 2;
    }
    return $ready;
}

// Connection //////////////////////////////////////////////////////////////////

/**
 * Connect and bind to the LDAP server, once per request. Credentials are only
 * sent over LDAPS or after StartTLS. Failures are registered as errors rather
 * than stopping the request, so the CRM change itself is still saved.
 * @param $reset true to drop the cached connection (for a new attempt).
 * @return The bound connection, or false.
 */
function ldap_conn ($reset = false) {
    static $conn = null;
    if ($reset) {
        $conn = null;
        return false;
    }
    if ($conn !== null) {
        return $conn;
    }
    $conn = false;
    if (!function_exists('ldap_connect')) {
        error_register('LDAP not updated: the PHP ldap extension is not installed');
        return false;
    }
    if (ldap_setting('host') === '' || ldap_base_dn() === '') {
        error_register('LDAP not updated: $config_ldap_host and $config_ldap_base_dn must be set');
        return false;
    }
    $where = crm_escape(ldap_uri());
    $ca = ldap_setting('ca_cert');
    if ($ca !== '') {
        ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $ca);
    }
    $c = ldap_connect(ldap_uri());
    if (!$c) {
        error_register("LDAP not updated: could not connect to $where");
        return false;
    }
    ldap_set_option($c, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($c, LDAP_OPT_REFERRALS, 0);
    ldap_set_option($c, LDAP_OPT_NETWORK_TIMEOUT, 5);
    ldap_set_option($c, LDAP_OPT_TIMELIMIT, 30);
    if (ldap_protocol() == 'ldap' && !@ldap_start_tls($c)) {
        error_register("LDAP not updated: StartTLS failed on $where (check the server certificate, or use ldaps)");
        return false;
    }
    if (!@ldap_bind($c, ldap_setting('user'), ldap_setting('password'))) {
        $hint = ldap_errno($c) == -1 ? ' (if the server is up, check that its certificate matches the host name and is trusted; see $config_ldap_ca_cert)' : '';
        error_register("LDAP not updated: could not bind to $where: " . crm_escape(ldap_error($c)) . $hint);
        return false;
    }
    $conn = $c;
    return $conn;
}

/**
 * Register the last LDAP error for an operation.
 * @param $conn The connection.
 * @param $action What was being done.
 */
function ldap_report_error ($conn, $action) {
    error_register('LDAP: could not ' . crm_escape($action) . ': ' . crm_escape(ldap_error($conn)));
}

// Directory helpers ///////////////////////////////////////////////////////////

/**
 * @param $value A value for one part of a DN.
 * @return The value escaped for use in a DN.
 */
function ldap_dn_value ($value) {
    return ldap_escape((string)$value, '', LDAP_ESCAPE_DN);
}

/**
 * @param $value A value for a search filter.
 * @return The value escaped for use in a filter.
 */
function ldap_filter_value ($value) {
    return ldap_escape((string)$value, '', LDAP_ESCAPE_FILTER);
}

/**
 * @param $dn A DN.
 * @return The DN in a form that can be compared with another.
 */
function ldap_dn_norm ($dn) {
    return strtolower(preg_replace('/\s*([,=+])\s*/', '$1', trim((string)$dn)));
}

/**
 * Read one entry.
 * @param $conn A bound connection.
 * @param $dn The entry's DN.
 * @param $attrs The attributes to read.
 * @return An array mapping lower-case attribute names to arrays of values,
 *   or null if there is no such entry.
 */
function ldap_entry ($conn, $dn, $attrs) {
    $res = @ldap_read($conn, $dn, '(objectClass=*)', $attrs);
    if (!$res) {
        return null;
    }
    $entries = ldap_get_entries($conn, $res);
    if (empty($entries['count'])) {
        return null;
    }
    $entry = array();
    foreach ($attrs as $attr) {
        $key = strtolower($attr);
        $entry[$key] = array();
        if (isset($entries[0][$key])) {
            for ($i = 0; $i < $entries[0][$key]['count']; $i++) {
                $entry[$key][] = $entries[0][$key][$i];
            }
        }
    }
    $entry['dn'] = $entries[0]['dn'];
    return $entry;
}

/**
 * @param $conn A bound connection.
 * @param $group_dn A group's DN.
 * @param $member_dn A member's DN.
 * @return true if $member_dn is a member of the group.
 */
function ldap_is_member ($conn, $group_dn, $member_dn) {
    $res = @ldap_read($conn, $group_dn, '(member=' . ldap_filter_value($member_dn) . ')', array('cn'));
    return $res && ldap_count_entries($conn, $res) > 0;
}

/**
 * Bring an entry's attributes in line with $attrs: changed values are
 * replaced, blank values removed. Attributes in $keep_blank are never removed.
 * @param $conn A bound connection.
 * @param $dn The entry's DN.
 * @param $attrs An array mapping attribute names to wanted values.
 * @param $entry The entry as read by ldap_entry() with these attributes.
 * @param $label Description for error messages.
 * @return true on success.
 */
function ldap_apply_attrs ($conn, $dn, $attrs, $entry, $label) {
    $replace = array();
    $remove = array();
    foreach ($attrs as $name => $value) {
        $current = isset($entry[strtolower($name)]) ? $entry[strtolower($name)] : array();
        $wanted = is_array($value) ? array_values($value) : ((string)$value === '' ? array() : array((string)$value));
        if ($wanted == $current) {
            continue;
        }
        if (empty($wanted)) {
            if (!empty($current)) {
                $remove[$name] = array();
            }
        } else {
            $replace[$name] = count($wanted) == 1 ? $wanted[0] : $wanted;
        }
    }
    $ok = true;
    if (!empty($replace) && !@ldap_mod_replace($conn, $dn, $replace)) {
        ldap_report_error($conn, "update $label");
        $ok = false;
    }
    if (!empty($remove) && !@ldap_mod_del($conn, $dn, $remove)) {
        ldap_report_error($conn, "update $label");
        $ok = false;
    }
    return $ok;
}

/**
 * Add any missing object classes to an entry.
 * @param $conn A bound connection.
 * @param $dn The entry's DN.
 * @param $classes The object classes the entry needs.
 * @param $entry The entry as read by ldap_entry(), with objectClass.
 * @param $label Description for error messages.
 */
function ldap_add_classes ($conn, $dn, $classes, $entry, $label) {
    $have = array_map('strtolower', $entry['objectclass']);
    $missing = array();
    foreach ($classes as $class) {
        if (!in_array(strtolower($class), $have)) {
            $missing[] = $class;
        }
    }
    if (!empty($missing) && !@ldap_mod_add($conn, $dn, array('objectClass' => $missing))) {
        ldap_report_error($conn, "update $label");
    }
}

// CRM data ////////////////////////////////////////////////////////////////////

/**
 * @param $cid A contact id.
 * @return The contact's username, or ''.
 */
function ldap_username ($cid) {
    $rows = crm_db_select("SELECT `username` FROM `user` WHERE `cid`=?", array((string)$cid));
    return empty($rows) ? '' : (string)$rows[0]['username'];
}

/**
 * @param $cid A contact id.
 * @param $exclude_sid A membership id to ignore (one being deleted).
 * @return The pids of the contact's current memberships.
 */
function ldap_current_pids ($cid, $exclude_sid = null) {
    $sql = "
        SELECT DISTINCT `pid`
        FROM `membership`
        WHERE `cid`=?
            AND `start` IS NOT null AND `start` <= CURDATE()
            AND (`end` IS null OR `end` >= CURDATE())
    ";
    $params = array((string)$cid);
    if (!empty($exclude_sid)) {
        $sql .= " AND `sid`<>?";
        $params[] = (string)$exclude_sid;
    }
    $pids = array();
    foreach (crm_db_select($sql, $params) as $row) {
        $pids[] = (string)$row['pid'];
    }
    return $pids;
}

/**
 * @param $cid A contact id.
 * @return The contact's ldap_user row, or null.
 */
function ldap_user_link ($cid) {
    $rows = crm_db_select("SELECT * FROM `ldap_user` WHERE `cid`=?", array((string)$cid));
    return empty($rows) ? null : $rows[0];
}

/**
 * @param $pid A plan id.
 * @return The plan's ldap_group row, or null.
 */
function ldap_group_link ($pid) {
    $rows = crm_db_select("SELECT * FROM `ldap_group` WHERE `pid`=?", array((string)$pid));
    return empty($rows) ? null : $rows[0];
}

// Users ///////////////////////////////////////////////////////////////////////

/**
 * @param $username A CRM username.
 * @return An error message if the username can't be used as a directory
 *   account name, or ''.
 */
function ldap_username_problem ($username) {
    if (ldap_type() == 'ad') {
        if (strlen($username) > 20) {
            return 'Active Directory account names are limited to 20 characters';
        }
        if (preg_match('/["\/\\\\\[\]:;|=,+*?<>@]/', $username) || substr($username, -1) == '.') {
            return 'the username contains characters Active Directory does not allow';
        }
    }
    return '';
}

/**
 * @param $username A CRM username.
 * @return The DN the user's account should have.
 */
function ldap_user_dn ($username) {
    $rdn = ldap_type() == 'ad' ? 'cn' : 'uid';
    return "$rdn=" . ldap_dn_value($username) . ',' . ldap_user_container();
}

/**
 * @return The object classes of a member account.
 */
function ldap_user_classes () {
    if (ldap_type() == 'ad') {
        return array('top', 'person', 'organizationalPerson', 'user');
    }
    $classes = array('top', 'person', 'organizationalPerson', 'inetOrgPerson');
    if (ldap_posix()) {
        $classes[] = 'posixAccount';
    }
    if (ldap_disable_method() == 'shadow') {
        $classes[] = 'shadowAccount';
    }
    return $classes;
}

/**
 * @param $contact A contact structure.
 * @param $username The contact's username.
 * @return The attributes a member account should have (not the RDN or objectClass).
 */
function ldap_user_attrs ($contact, $username) {
    $first = trim((string)$contact['firstName']);
    $last = trim((string)$contact['lastName']);
    $display = trim("$first $last");
    $attrs = array(
        'givenName' => $first
        , 'sn' => $last === '' ? $username : $last
        , 'displayName' => $display === '' ? $username : $display
        , 'mail' => trim((string)$contact['email'])
        , 'telephoneNumber' => trim((string)$contact['phone'])
        , 'employeeNumber' => (string)$contact['cid']
    );
    if (ldap_type() == 'ad') {
        $attrs['sAMAccountName'] = $username;
        $suffix = ldap_upn_suffix();
        $attrs['userPrincipalName'] = $suffix === '' ? '' : "$username@$suffix";
    } else {
        $attrs['cn'] = $attrs['displayName'];
        if (ldap_posix()) {
            $attrs['uidNumber'] = (string)((int)ldap_setting('uid_base', 10000) + (int)$contact['cid']);
            $attrs['gidNumber'] = (string)(int)ldap_setting('gid', 100);
            $attrs['homeDirectory'] = '/home/' . $username;
        }
    }
    return $attrs;
}

/**
 * @return The attributes read when checking a member account.
 */
function ldap_user_read_attrs () {
    $attrs = array_keys(ldap_user_attrs(array('cid' => 0, 'firstName' => '', 'lastName' => '', 'email' => '', 'phone' => ''), 'x'));
    $attrs[] = 'objectClass';
    if (ldap_type() == 'ad') {
        $attrs[] = 'userAccountControl';
    } else if (ldap_disable_method() == 'shadow') {
        $attrs[] = 'shadowExpire';
    } else if (ldap_disable_method() == 'ppolicy') {
        $attrs[] = 'pwdAccountLockedTime';
    }
    return $attrs;
}

/**
 * Make sure a contact's directory account exists and matches the CRM:
 * created if missing (disabled), adopted if an entry already has its DN,
 * renamed if its username or the configured container changed.
 * @param $conn A bound connection.
 * @param $cid The contact id.
 * @return The account's entry (see ldap_entry()) or null if the contact has
 *   no usable account.
 */
function ldap_user_ensure ($conn, $cid) {
    $contact = crm_get_one('contact', array('cid' => $cid));
    $username = empty($contact) ? '' : ldap_username($cid);
    if ($username === '') {
        return null;
    }
    $problem = ldap_username_problem($username);
    if ($problem !== '') {
        error_register('LDAP: no account for ' . crm_escape($username) . ": $problem");
        return null;
    }
    $dn = ldap_user_dn($username);
    $link = ldap_user_link($cid);
    $read = ldap_user_read_attrs();
    // Move or rename an account the CRM already manages
    if ($link && ldap_dn_norm($link['dn']) != ldap_dn_norm($dn)) {
        if (ldap_entry($conn, $link['dn'], array('objectClass'))) {
            list($rdn) = explode(',', $dn, 2);
            if (!@ldap_rename($conn, $link['dn'], $rdn, ldap_user_container(), true)) {
                ldap_report_error($conn, 'rename account ' . $link['dn'] . ' to ' . $dn);
                return null;
            }
        }
        crm_db_execute("UPDATE `ldap_user` SET `dn`=? WHERE `cid`=?", array($dn, (string)$cid));
    }
    $attrs = ldap_user_attrs($contact, $username);
    $entry = ldap_entry($conn, $dn, $read);
    if ($entry) {
        // Existing entry: adopt it if the CRM didn't make it, then update it
        if (!$link) {
            crm_db_execute("INSERT INTO `ldap_user` (`cid`, `dn`, `created`, `password_set`) VALUES (?, ?, 0, 0)", array((string)$cid, $dn));
        }
        ldap_add_classes($conn, $dn, ldap_user_classes(), $entry, "account $username");
        ldap_apply_attrs($conn, $dn, $attrs, $entry, "account $username");
        return ldap_entry($conn, $dn, $read);
    }
    // New entry
    $info = array('objectClass' => ldap_user_classes());
    $info[ldap_type() == 'ad' ? 'cn' : 'uid'] = $username;
    foreach ($attrs as $name => $value) {
        if ((string)$value !== '') {
            $info[$name] = $value;
        }
    }
    // New accounts start disabled; ldap_user_set_enabled() enables them
    if (ldap_type() == 'ad') {
        $info['userAccountControl'] = '514';
    } else if (ldap_disable_method() == 'shadow') {
        $info['shadowExpire'] = '1';
    }
    if (!@ldap_add($conn, $dn, $info)) {
        ldap_report_error($conn, "add account $username");
        return null;
    }
    crm_db_execute("
        INSERT INTO `ldap_user` (`cid`, `dn`, `created`, `password_set`) VALUES (?, ?, 1, 0)
        ON DUPLICATE KEY UPDATE `dn`=VALUES(`dn`), `created`=1, `password_set`=0
    ", array((string)$cid, $dn));
    return ldap_entry($conn, $dn, $read);
}

/**
 * Enable or disable an account. An AD account is only enabled once the CRM
 * has set its password.
 * @param $conn A bound connection.
 * @param $cid The contact id.
 * @param $entry The account's entry from ldap_user_ensure().
 * @param $enabled true to enable.
 */
function ldap_user_set_enabled ($conn, $cid, $entry, $enabled) {
    $dn = $entry['dn'];
    $link = ldap_user_link($cid);
    if (ldap_type() == 'ad') {
        $uac = empty($entry['useraccountcontrol']) ? 512 : (int)$entry['useraccountcontrol'][0];
        $want_enabled = $enabled && !empty($link['password_set']);
        $new = $want_enabled ? ($uac & ~2) : ($uac | 2);
        if ($new != $uac && !@ldap_mod_replace($conn, $dn, array('userAccountControl' => (string)$new))) {
            ldap_report_error($conn, ($want_enabled ? 'enable' : 'disable') . " account $dn");
        }
        return;
    }
    switch (ldap_disable_method()) {
        case 'shadow':
            $attr = 'shadowExpire';
            $value = '1';
            break;
        case 'ppolicy':
            $attr = 'pwdAccountLockedTime';
            $value = '000001010000Z';
            break;
        default:
            return;
    }
    $locked = !empty($entry[strtolower($attr)]);
    if ($enabled && $locked && !@ldap_mod_del($conn, $dn, array($attr => array()))) {
        ldap_report_error($conn, "enable account $dn");
    }
    if (!$enabled && !$locked && !@ldap_mod_replace($conn, $dn, array($attr => $value))) {
        ldap_report_error($conn, "disable account $dn");
    }
}

/**
 * Set an account's password. Called with the plain-text password when it is
 * set in the CRM; it is never stored or logged.
 * @param $conn A bound connection.
 * @param $cid The contact id.
 * @param $dn The account's DN.
 * @param $password The plain-text password.
 * @return true on success.
 */
function ldap_user_write_password ($conn, $cid, $dn, $password) {
    if (ldap_type() == 'ad') {
        $value = iconv('UTF-8', 'UTF-16LE', '"' . $password . '"');
        $ok = @ldap_mod_replace($conn, $dn, array('unicodePwd' => $value));
    } else {
        // Let the server hash it (Password Modify extended operation),
        // falling back to a salted SHA hash where that isn't supported
        $ok = function_exists('ldap_exop_passwd') && @ldap_exop_passwd($conn, $dn, '', $password) !== false;
        if (!$ok) {
            $salt = random_bytes(8);
            $value = '{SSHA}' . base64_encode(sha1($password . $salt, true) . $salt);
            $ok = @ldap_mod_replace($conn, $dn, array('userPassword' => $value));
        }
    }
    if (!$ok) {
        $hint = ldap_type() == 'ad' ? ' (it may not meet the domain password policy)' : '';
        ldap_report_error($conn, "set the directory password for $dn$hint");
        return false;
    }
    crm_db_execute("UPDATE `ldap_user` SET `password_set`=1 WHERE `cid`=?", array((string)$cid));
    return true;
}

/**
 * Remove a contact's account: deleted if the CRM created it, otherwise
 * disabled and taken out of the plan groups.
 * @param $cid The contact id.
 */
function ldap_user_remove ($cid) {
    $link = ldap_user_link($cid);
    if (!$link) {
        return;
    }
    $conn = ldap_conn();
    if (!$conn) {
        return;
    }
    $entry = ldap_entry($conn, $link['dn'], ldap_user_read_attrs());
    if ($entry) {
        if (!empty($link['created'])) {
            if (!@ldap_delete($conn, $entry['dn'])) {
                ldap_report_error($conn, 'delete account ' . $entry['dn']);
                return;
            }
        } else {
            ldap_user_set_enabled($conn, $cid, $entry, false);
            foreach (crm_db_select("SELECT `dn` FROM `ldap_group`") as $group) {
                if (ldap_is_member($conn, $group['dn'], $entry['dn']) && !@ldap_mod_del($conn, $group['dn'], array('member' => $entry['dn']))) {
                    ldap_report_error($conn, 'remove ' . $entry['dn'] . ' from ' . $group['dn']);
                }
            }
        }
    }
    crm_db_execute("DELETE FROM `ldap_user` WHERE `cid`=?", array((string)$cid));
}

// Groups //////////////////////////////////////////////////////////////////////

/**
 * @param $plan_name A plan name.
 * @return The directory group name for the plan.
 */
function ldap_group_name ($plan_name) {
    return ldap_setting('group_prefix') . trim((string)$plan_name);
}

/**
 * @param $plan_name A plan name.
 * @return The DN the plan's group should have.
 */
function ldap_group_dn ($plan_name) {
    return 'cn=' . ldap_dn_value(ldap_group_name($plan_name)) . ',' . ldap_group_container();
}

/**
 * Make sure a plan's group exists: created if missing, adopted if an entry
 * already has its DN, renamed if the plan was renamed. OpenLDAP groups
 * (groupOfNames) always list the group itself as a member, since they may
 * not be empty.
 * @param $conn A bound connection.
 * @param $pid The plan id.
 * @return The group's DN, or null.
 */
function ldap_group_ensure ($conn, $pid) {
    $plan = crm_get_one('member_plan', array('pid' => $pid));
    if (empty($plan) || trim($plan['name']) === '') {
        return null;
    }
    $name = ldap_group_name($plan['name']);
    $dn = ldap_group_dn($plan['name']);
    $link = ldap_group_link($pid);
    if ($link && ldap_dn_norm($link['dn']) != ldap_dn_norm($dn)) {
        if (ldap_entry($conn, $link['dn'], array('objectClass'))) {
            list($rdn) = explode(',', $dn, 2);
            if (!@ldap_rename($conn, $link['dn'], $rdn, ldap_group_container(), true)) {
                ldap_report_error($conn, 'rename group ' . $link['dn'] . ' to ' . $dn);
                return null;
            }
        }
        crm_db_execute("UPDATE `ldap_group` SET `dn`=? WHERE `pid`=?", array($dn, (string)$pid));
    }
    $sam = substr(preg_replace('/["\/\\\\\[\]:;|=,+*?<>@]/', '', $name), 0, 64);
    $attrs = array('description' => $name);
    if (ldap_type() == 'ad') {
        $attrs['sAMAccountName'] = $sam;
    }
    $entry = ldap_entry($conn, $dn, array_merge(array('objectClass'), array_keys($attrs)));
    if ($entry) {
        if (!$link) {
            crm_db_execute("INSERT INTO `ldap_group` (`pid`, `dn`, `created`) VALUES (?, ?, 0)", array((string)$pid, $dn));
        }
        ldap_apply_attrs($conn, $dn, $attrs, $entry, "group $name");
        if (in_array('groupofnames', array_map('strtolower', $entry['objectclass'])) && !ldap_is_member($conn, $dn, $dn)) {
            @ldap_mod_add($conn, $dn, array('member' => $dn));
        }
        return $dn;
    }
    if (ldap_type() == 'ad') {
        // Global security group
        $info = array('objectClass' => array('top', 'group'), 'cn' => $name, 'groupType' => '-2147483646') + $attrs;
    } else {
        $info = array('objectClass' => array('top', 'groupOfNames'), 'cn' => $name, 'member' => $dn) + $attrs;
    }
    if (!@ldap_add($conn, $dn, $info)) {
        ldap_report_error($conn, "add group $name");
        return null;
    }
    crm_db_execute("
        INSERT INTO `ldap_group` (`pid`, `dn`, `created`) VALUES (?, ?, 1)
        ON DUPLICATE KEY UPDATE `dn`=VALUES(`dn`), `created`=1
    ", array((string)$pid, $dn));
    return $dn;
}

/**
 * Remove a plan's group: deleted if the CRM created it, otherwise left alone.
 * @param $pid The plan id.
 */
function ldap_group_remove ($pid) {
    $link = ldap_group_link($pid);
    if (!$link) {
        return;
    }
    if (!empty($link['created'])) {
        $conn = ldap_conn();
        if (!$conn) {
            return;
        }
        if (ldap_entry($conn, $link['dn'], array('objectClass')) && !@ldap_delete($conn, $link['dn'])) {
            ldap_report_error($conn, 'delete group ' . $link['dn']);
            return;
        }
    }
    crm_db_execute("DELETE FROM `ldap_group` WHERE `pid`=?", array((string)$pid));
}

// Synchronisation /////////////////////////////////////////////////////////////

/**
 * Bring one contact's account in line with the CRM: the account exists,
 * belongs to the groups of the plans the contact currently holds and no
 * others, and is enabled only while the contact has a current membership.
 * @param $cid The contact id.
 * @param $exclude_sid A membership id to ignore (one being deleted).
 * @return true if the account was synchronised.
 */
function ldap_sync_contact ($cid, $exclude_sid = null) {
    if (ldap_username($cid) === '' && !ldap_user_link($cid)) {
        return false;
    }
    $conn = ldap_conn();
    if (!$conn) {
        return false;
    }
    $entry = ldap_user_ensure($conn, $cid);
    if (!$entry) {
        return false;
    }
    $dn = $entry['dn'];
    $current = ldap_current_pids($cid, $exclude_sid);
    foreach ($current as $pid) {
        ldap_group_ensure($conn, $pid);
    }
    foreach (crm_db_select("SELECT * FROM `ldap_group`") as $group) {
        $is_member = ldap_is_member($conn, $group['dn'], $dn);
        $should_be = in_array((string)$group['pid'], $current);
        if ($should_be && !$is_member && !@ldap_mod_add($conn, $group['dn'], array('member' => $dn))) {
            ldap_report_error($conn, "add $dn to " . $group['dn']);
        }
        if (!$should_be && $is_member && !@ldap_mod_del($conn, $group['dn'], array('member' => $dn))) {
            ldap_report_error($conn, "remove $dn from " . $group['dn']);
        }
    }
    ldap_user_set_enabled($conn, $cid, $entry, !empty($current));
    return true;
}

/**
 * Synchronise everything: groups for every plan, accounts for every contact
 * with a username, and removal of accounts and groups whose contact or plan
 * no longer exists. Run daily (see sync.php) so memberships that start or end
 * by date take effect.
 * @return An array of counts: users, groups, removed.
 */
function ldap_sync_all () {
    $counts = array('users' => 0, 'groups' => 0, 'removed' => 0);
    if (!ldap_ready()) {
        error_register('LDAP not updated: run Upgrade to install the ldap module tables');
        return $counts;
    }
    $conn = ldap_conn();
    if (!$conn) {
        return $counts;
    }
    foreach (crm_db_select("SELECT `pid` FROM `plan`") as $plan) {
        if (ldap_group_ensure($conn, $plan['pid'])) {
            $counts['groups']++;
        }
    }
    foreach (crm_db_select("SELECT `pid` FROM `ldap_group` WHERE `pid` NOT IN (SELECT `pid` FROM `plan`)") as $gone) {
        ldap_group_remove($gone['pid']);
        $counts['removed']++;
    }
    foreach (crm_db_select("SELECT `cid` FROM `user` WHERE `username`<>'' AND `cid` IN (SELECT `cid` FROM `contact`)") as $user) {
        if (ldap_sync_contact($user['cid'])) {
            $counts['users']++;
        }
    }
    foreach (crm_db_select("
        SELECT `cid` FROM `ldap_user`
        WHERE `cid` NOT IN (SELECT `cid` FROM `user` WHERE `username`<>'' AND `cid` IN (SELECT `cid` FROM `contact`))
    ") as $gone) {
        ldap_user_remove($gone['cid']);
        $counts['removed']++;
    }
    return $counts;
}

// Hooks ///////////////////////////////////////////////////////////////////////

/**
 * Update the directory when a contact changes.
 * @param $contact The contact data array.
 * @param $op The operation being performed.
 */
function ldap_contact_api ($contact, $op) {
    if (!ldap_ready()) {
        return $contact;
    }
    switch ($op) {
        case 'create':
        case 'update':
            ldap_sync_contact($contact['cid']);
            break;
        case 'delete':
            ldap_user_remove($contact['cid']);
            break;
    }
    return $contact;
}

/**
 * Update the directory when a plan changes.
 * @param $plan The plan data array.
 * @param $op The operation being performed.
 */
function ldap_member_plan_api ($plan, $op) {
    if (!ldap_ready()) {
        return $plan;
    }
    switch ($op) {
        case 'create':
        case 'update':
            $conn = ldap_conn();
            if ($conn) {
                ldap_group_ensure($conn, $plan['pid']);
            }
            break;
        case 'delete':
            ldap_group_remove($plan['pid']);
            break;
    }
    return $plan;
}

/**
 * Update the directory when a membership changes.
 * @param $membership The membership data array.
 * @param $op The operation being performed.
 */
function ldap_member_membership_api ($membership, $op) {
    if (!ldap_ready()) {
        return $membership;
    }
    switch ($op) {
        case 'add':
        case 'update':
            ldap_sync_contact($membership['cid']);
            break;
        case 'delete':
            // Called before the membership is deleted
            ldap_sync_contact($membership['cid'], $membership['sid']);
            break;
    }
    return $membership;
}

/**
 * Hook called by the user module with a plain-text password: 'set' when a
 * password is set, 'login' after a successful log in. On log in the
 * password is only written if the directory doesn't have it yet, which
 * brings accounts created before their owner's password was known up to date.
 * @param $cid The contact id.
 * @param $password The plain-text password.
 * @param $context 'set' or 'login'.
 */
function ldap_user_password ($cid, $password, $context) {
    if (!ldap_ready()) {
        return;
    }
    if (ldap_username($cid) === '') {
        return;
    }
    $link = ldap_user_link($cid);
    if ($context == 'login' && $link && !empty($link['password_set'])) {
        return;
    }
    $conn = ldap_conn();
    if (!$conn) {
        return;
    }
    $entry = ldap_user_ensure($conn, $cid);
    if ($entry && ldap_user_write_password($conn, $cid, $entry['dn'], $password)) {
        // An AD account can only be enabled once it has a password
        ldap_sync_contact($cid);
    }
}

// Pages ///////////////////////////////////////////////////////////////////////

/**
 * @return An array of pages provided by this module.
 */
function ldap_page_list () {
    $pages = array();
    if (user_access('ldap_sync')) {
        $pages[] = 'ldap';
    }
    return $pages;
}

/**
 * @return A table of the LDAP settings and status.
 */
function ldap_status_table () {
    if (!user_access('ldap_sync')) {
        return null;
    }
    if (!ldap_ready()) {
        return array('id' => '', 'class' => '', 'columns' => array(array('title' => 'Status')), 'rows' => array(array('Run Upgrade to install the ldap module tables')));
    }
    $users = crm_db_select("SELECT COUNT(*) AS `n`, SUM(`password_set`) AS `p`, SUM(`created`) AS `c` FROM `ldap_user`");
    $groups = crm_db_select("SELECT COUNT(*) AS `n` FROM `ldap_group`");
    $rows = array(
        'Directory' => ldap_type() == 'ad' ? 'Active Directory' : 'OpenLDAP / Synology'
        , 'Server' => ldap_uri() . (ldap_protocol() == 'ldap' ? ' (StartTLS)' : '')
        , 'Service account' => ldap_setting('user')
        , 'Accounts in' => ldap_user_container()
        , 'Groups in' => ldap_group_container()
        , 'Accounts managed' => (int)$users[0]['n'] . ' (' . (int)$users[0]['c'] . ' created by the CRM, ' . (int)$users[0]['p'] . ' with a password set)'
        , 'Groups managed' => (int)$groups[0]['n']
    );
    if (ldap_type() == 'openldap') {
        $rows['Lapsed accounts'] = array('shadow' => 'disabled with shadowExpire', 'ppolicy' => 'locked with pwdAccountLockedTime', 'none' => 'not disabled (removed from groups only)')[ldap_disable_method()];
    }
    $table = array('id' => '', 'class' => '', 'columns' => array(), 'rows' => array(array()));
    foreach ($rows as $title => $value) {
        $table['columns'][] = array('title' => $title);
        $table['rows'][0][] = crm_escape($value);
    }
    return $table;
}

/**
 * @return The form structure for running a full synchronisation.
 */
function ldap_sync_form () {
    if (!user_access('ldap_sync')) {
        return null;
    }
    return array(
        'type' => 'form'
        , 'method' => 'post'
        , 'command' => 'ldap_sync'
        , 'fields' => array(
            array(
                'type' => 'fieldset'
                , 'label' => 'Synchronise'
                , 'fields' => array(
                    array(
                        'type' => 'message'
                        , 'value' => '<p>Creates or updates a directory account for every contact with a username and a group for every plan, sets group membership from current memberships, disables accounts without a current membership, and removes accounts and groups whose contact or plan was deleted. Memberships that start or end by date only take effect when this runs, so schedule <code>php modules/ldap/sync.php</code> daily as well.</p>'
                    )
                    , array(
                        'type' => 'submit'
                        , 'value' => 'Sync now'
                    )
                )
            )
        )
    );
}

/**
 * Handle a synchronisation request.
 * @return The url to display on completion.
 */
function command_ldap_sync () {
    if (!user_access('ldap_sync')) {
        error_register('Permission denied: ldap_sync');
        return crm_url();
    }
    $counts = ldap_sync_all();
    message_register("LDAP synchronised: $counts[users] account(s), $counts[groups] group(s), $counts[removed] removed");
    return crm_url('ldap');
}

/**
 * Page hook. Adds module content to a page before it is rendered.
 * @param &$page_data Reference to data about the page being rendered.
 * @param $page_name The name of the page being rendered.
 * @param $options The array of options passed to theme('page').
 */
function ldap_page (&$page_data, $page_name, $options) {
    switch ($page_name) {
        case 'ldap':
            if (!user_access('ldap_sync')) {
                return;
            }
            page_set_title($page_data, 'LDAP');
            $content = theme('table_vertical', crm_get_table('ldap_status'));
            $content .= theme('form', crm_get_form('ldap_sync'));
            page_add_content_top($page_data, $content, 'View');
            break;
    }
}
