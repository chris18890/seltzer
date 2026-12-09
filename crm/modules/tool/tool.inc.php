<?php

/*
    Copyright 2009-2026 Edward L. Platt <ed@elplatt.com>
    Copyright 2013-2026 Micahel Roach <https://github.com/FlinchyMcFlincherson>
    Copyright 2013-2026 Chris Murray <chris.f.murray@hotmail.co.uk>
    
    This file is part of the Seltzer CRM Project
    tool.inc.php - Tool module
    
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

// Installation functions //////////////////////////////////////////////////////

/**
 * @return This module's revision number. Each new release should increment
 * this number.
 */
function tool_revision () {
    return 3;
}

/**
 * @return An array of the permissions provided by this module.
 */
function tool_permissions () {
    return array(
        'tool_view'
        , 'tool_edit'
        , 'tool_delete'
    );
}

/**
 * Install or upgrade this module.
 * @param $old_revision The last installed revision of this module, or 0 if the
 *   module has never been installed.
 */
function tool_install($old_revision = 0) {
    global $db_connect;
    if ($old_revision < 1) {
        $sql = "
            CREATE TABLE IF NOT EXISTS `tool` (
                `tool_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT
                , `tool_name` varchar(255) NOT NULL
                , `tool_manufacturer` varchar(255) NOT NULL
                , `tool_modelNum` varchar(255) NOT NULL
                , `tool_serialNum` varchar(255) NOT NULL
                , `tool_class` varchar(255) NOT NULL
                , `tool_inductionRequired` tinyint(1) NOT NULL
                , `tool_acquiredDate` date DEFAULT NULL
                , `tool_releasedDate` date DEFAULT NULL
                , `tool_purchasePrice` decimal(4,2) NOT NULL
                , `tool_deprecSched` varchar(255) NOT NULL
                , `tool_recoveredCost` decimal(4,2) NOT NULL
                , `tool_owner` mediumint(8) NOT NULL
                , `tool_createdBy` mediumint(8) NOT NULL
                , `tool_created` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
                , `tool_notes` text NOT NULL
                , PRIMARY KEY (`tool_id`)
            ) ENGINE=MyISAM DEFAULT CHARSET=utf8 AUTO_INCREMENT=1;
        ";
        $res = mysqli_query($db_connect, $sql);
        if (!$res) crm_error(mysqli_error($db_connect));
        // Create default permissions
        $roles = array(
            '1' => 'authenticated'
            , '2' => 'member'
            , '3' => 'director'
            , '4' => 'president'
            , '5' => 'vp'
            , '6' => 'secretary'
            , '7' => 'treasurer'
            , '8' => 'webAdmin'
        );
        $default_perms = array(
            'member' => array('tool_view')
            , 'director' => array('tool_view', 'tool_edit', 'tool_delete')
            , 'webAdmin' => array('tool_view', 'tool_edit', 'tool_delete')
        );
        foreach ($roles as $rid => $role) {
            $esc_rid = mysqli_real_escape_string($db_connect, $rid);
            if (array_key_exists($role, $default_perms)) {
                foreach ($default_perms[$role] as $perm) {
                    $esc_perm = mysqli_real_escape_string($db_connect, $perm);
                    $sql = "
                        INSERT INTO `role_permission`
                        (`rid`, `permission`)
                        VALUES
                        ('$esc_rid', '$esc_perm')
                    ";
                    $res = mysqli_query($db_connect, $sql);
                    if (!$res) crm_error(mysqli_error($db_connect));
                }
            }
        }
    }
    if ($old_revision < 2) {
        $sql = "
            ALTER TABLE `tool` ENGINE=InnoDB, CONVERT TO CHARACTER SET utf8mb4;
        ";
        $res = mysqli_query($db_connect, $sql);
        if (!$res) crm_error(mysqli_error($db_connect));
    }
    if ($old_revision < 3) {
        // decimal(4,2) capped prices at 99.99; allow up to 99,999,999.99
        $sql = "
            ALTER TABLE `tool`
                MODIFY `tool_purchasePrice` decimal(10,2) NOT NULL
                , MODIFY `tool_recoveredCost` decimal(10,2) NOT NULL
            ;
        ";
        $res = mysqli_query($db_connect, $sql);
        if (!$res) crm_error(mysqli_error($db_connect));
    }
}
// Utility functions ///////////////////////////////////////////////////////////

/**
 * @return An array mapping the tool columns a form can set to their labels.
 */
function tool_field_labels () {
    return array(
        'tool_name' => 'Tool Name'
        , 'tool_manufacturer' => 'Manufacturer'
        , 'tool_modelNum' => 'Model Number'
        , 'tool_serialNum' => 'Serial Number'
        , 'tool_class' => 'Tool Class'
        , 'tool_inductionRequired' => 'Induction Required'
        , 'tool_acquiredDate' => 'Acquired Date'
        , 'tool_releasedDate' => 'Released Date'
        , 'tool_purchasePrice' => 'Purchase Price'
        , 'tool_deprecSched' => 'Depreciation Schedule'
        , 'tool_recoveredCost' => 'Recovered Cost'
        , 'tool_owner' => 'Owner'
        , 'tool_notes' => 'Notes'
    );
}

/**
 * Return the description of a tool.
 * @param $tool_id The tool_id of the tool.
 * @return The description, escaped for html.
 */
function tool_description ($tool_id) {
    // Get tool data
    $tool = (user_access('tool_view') && !empty($tool_id)) ? crm_get_one('tool', array('tool_id' => $tool_id)) : array();
    if (empty($tool)) {
        return '';
    }
    // Construct description
    return crm_escape("Tool: $tool[tool_name], Manufacturer: $tool[tool_manufacturer], Model: $tool[tool_modelNum]");
}

/**
 * @param $date A date string.
 * @return true if $date is a real date in the format YYYY-MM-DD.
 */
function tool_date_valid ($date) {
    $date = (string)$date;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    list($year, $month, $day) = array_map('intval', explode('-', $date));
    return checkdate($month, $day, $year);
}

// DB to Object mapping ////////////////////////////////////////////////////////

/**
 * Return data for one or more tools.
 * @param $opts An associative array of options, possible keys are:
 *   'tool_id' If specified, returns a single tool with the matching id,
 *   'filter' An array mapping filter names to filter values
 * @return An array with each element representing a tool.
 */
function tool_data ($opts = array()) {
    $params = array();
    // Construct query for tools
    $sql = "
        SELECT *
        FROM `tool`
        WHERE 1
    ";
    if (!empty($opts['tool_id'])) {
        $sql .= "
            AND `tool`.`tool_id`=?
        ";
        $params[] = (string)$opts['tool_id'];
    }
    $sql .= "
        ORDER BY `tool_name`, `tool_id` ASC
    ";
    return crm_db_select($sql, $params);
}

/**
 * Check and tidy tool values.
 * @param $values An array of tool columns to values.
 * @return The tidied values, or false after registering errors.
 */
function tool_normalise ($values) {
    $labels = tool_field_labels();
    $errors = array();
    foreach ($values as $field => $value) {
        $value = trim((string)$value);
        switch ($field) {
            case 'tool_name':
                if ($value === '') {
                    $errors[] = "$labels[$field] is required";
                }
                // Fall through to the length check
            case 'tool_manufacturer':
            case 'tool_modelNum':
            case 'tool_serialNum':
            case 'tool_class':
            case 'tool_deprecSched':
                if (strlen($value) > 255) {
                    $errors[] = "$labels[$field] must be 255 characters or fewer";
                }
                break;
            case 'tool_inductionRequired':
                $value = empty($value) ? '0' : '1';
                break;
            case 'tool_acquiredDate':
            case 'tool_releasedDate':
                if ($value === '') {
                    $value = null;
                } else if (!tool_date_valid($value)) {
                    $errors[] = "$labels[$field] must be a date in the format YYYY-MM-DD";
                }
                break;
            case 'tool_purchasePrice':
            case 'tool_recoveredCost':
                $value = str_replace(array(',', '£', '$', '€'), '', $value);
                if ($value === '') {
                    $value = '0';
                } else if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $value)) {
                    $errors[] = "$labels[$field] must be an amount such as 125.50";
                }
                break;
            case 'tool_owner':
                if ($value === '' || $value === '0') {
                    $value = '0';
                } else if (!ctype_digit($value) || !crm_get_one('contact', array('cid' => $value))) {
                    $errors[] = "$labels[$field] not found";
                }
                break;
        }
        $values[$field] = $value;
    }
    if (empty($errors) && !empty($values['tool_acquiredDate']) && !empty($values['tool_releasedDate']) && $values['tool_releasedDate'] < $values['tool_acquiredDate']) {
        $errors[] = "$labels[tool_releasedDate] must not be before $labels[tool_acquiredDate]";
    }
    if (!empty($errors)) {
        foreach ($errors as $error) {
            error_register('Tool not saved: ' . $error);
        }
        return false;
    }
    return $values;
}

/**
 * Save a tool structure. If $tool has a 'tool_id' element, an existing tool will
 * be updated, otherwise a new tool will be created. Only the tool columns
 * present in $tool are changed.
 * @param $tool The tool structure
 * @return The tool structure as it now exists in the database, or null on failure.
 */
function tool_save ($tool) {
    $values = array();
    foreach (array_keys(tool_field_labels()) as $field) {
        if (array_key_exists($field, $tool)) {
            $values[$field] = $tool[$field];
        }
    }
    if (!empty($tool['tool_id'])) {
        // Update existing tool
        if (!crm_get_one('tool', array('tool_id' => $tool['tool_id']))) {
            error_register('Tool not found');
            return null;
        }
        $values = tool_normalise($values);
        if ($values === false) {
            return null;
        }
        if (!empty($values)) {
            $clauses = array();
            foreach (array_keys($values) as $col) {
                $clauses[] = "`$col`=?";
            }
            $params = array_values($values);
            $params[] = (string)$tool['tool_id'];
            crm_db_execute("
                UPDATE `tool`
                SET " . implode(', ', $clauses) . "
                WHERE `tool_id`=?
            ", $params);
        }
        $tool_id = $tool['tool_id'];
        message_register('Tool updated');
    } else {
        // Insert new tool; columns not given get their blank value
        $values = array_merge(array_fill_keys(array_keys(tool_field_labels()), ''), $values);
        $values = tool_normalise($values);
        if ($values === false) {
            return null;
        }
        $values['tool_createdBy'] = (string)(int)user_id();
        $values['tool_created'] = date('Y-m-d H:i:s');
        crm_db_execute("
            INSERT INTO `tool`
            (`" . implode('`, `', array_keys($values)) . "`)
            VALUES
            (?" . str_repeat(', ?', count($values) - 1) . ")
        ", array_values($values));
        $tool_id = crm_db_insert_id();
        message_register('Tool added');
    }
    return crm_get_one('tool', array('tool_id' => $tool_id));
}

/**
 * Delete a tool.
 * @param $tool The tool data structure to delete, must have a 'tool_id' element.
 */
function tool_delete ($tool) {
    if (empty($tool['tool_id'])) {
        return;
    }
    $deleted = crm_db_execute("
        DELETE FROM `tool`
        WHERE `tool_id`=?
    ", array((string)$tool['tool_id']));
    if ($deleted > 0) {
        message_register('Tool deleted.');
    }
}

// Autocomplete functions //////////////////////////////////////////////////////

/**
 * Return a list of contacts matching a text fragment, for the tool forms.
 * @param $fragment
 */
function tool_contact_autocomplete ($fragment) {
    $data = array();
    if (!user_access('tool_edit') || strlen(trim((string)$fragment)) < 2) {
        return $data;
    }
    foreach (crm_get_data('contact', array('filter'=>array('nameLike'=>$fragment))) as $contact) {
        $data[] = array(
            'value' => $contact['cid']
            , 'label' => contact_plain_name($contact)
        );
    }
    return $data;
}

// Table data structures ///////////////////////////////////////////////////////

/**
 * @param $tool A tool structure.
 * @return The ops cell for a tool row.
 */
function tool_ops ($tool) {
    $ops = array();
    if (user_access('tool_edit')) {
        $ops[] = '<a href="' . crm_escape(crm_url('tool&tool_id=' . (int)$tool['tool_id'] . '&tab=edit')) . '">edit</a>';
    }
    if (user_access('tool_delete')) {
        $ops[] = '<a href="' . crm_escape(crm_url('delete&type=tool&id=' . (int)$tool['tool_id'])) . '">delete</a>';
    }
    return join(' ', $ops);
}

/**
 * @param $cid A contact id, or 0.
 * @param $export true for plain text.
 * @return The contact's name for a table cell.
 */
function tool_contact_cell ($cid, $export) {
    if (empty($cid)) {
        return '';
    }
    return theme('contact_name', $cid, !$export);
}

/**
 * Return an abbreviated table structure representing tools.
 * @param $opts Options to pass to tool_data().
 * @return The table structure.
 */
function tool_table ($opts = array()) {
    // Ensure user is allowed to view tools
    if (!user_access('tool_view')) {
        return null;
    }
    if (!is_array($opts)) {
        $opts = array();
    }
    $export = !empty($opts['export']);
    $show_ops = !$export && (user_access('tool_edit') || user_access('tool_delete'));
    // Create table structure
    $table = array(
        'id' => ''
        , 'class' => ''
        , 'rows' => array()
        , 'columns' => array()
    );
    foreach (array('Name', 'Manufacturer', 'Model Number', 'Serial Number', 'Induction Required', 'Owner', 'Notes') as $title) {
        $table['columns'][] = array('title' => $title);
    }
    if ($show_ops) {
        $table['columns'][] = array('title' => 'Ops');
    }
    // Loop through tool data
    foreach (tool_data($opts) as $tool) {
        $row = array();
        $row[] = $export ? crm_escape($tool['tool_name']) : theme('tool_name', $tool, true);
        $row[] = crm_escape($tool['tool_manufacturer']);
        $row[] = crm_escape($tool['tool_modelNum']);
        $row[] = crm_escape($tool['tool_serialNum']);
        $row[] = $tool['tool_inductionRequired'] ? 'Yes' : 'No';
        $row[] = tool_contact_cell($tool['tool_owner'], $export);
        $row[] = crm_escape($tool['tool_notes']);
        if ($show_ops) {
            $row[] = tool_ops($tool);
        }
        $table['rows'][] = $row;
    }
    return $table;
}

/**
 * Return a detailed table structure representing tools. Prices, the
 * depreciation schedule and who added the tool are only shown to staff who
 * can edit tools.
 * @param $opts Options to pass to tool_data().
 * @return The table structure.
 */
function tool_detail_table ($opts = array()) {
    // Ensure user is allowed to view tools
    if (!user_access('tool_view')) {
        return null;
    }
    if (!is_array($opts)) {
        $opts = array();
    }
    $export = !empty($opts['export']);
    $staff = user_access('tool_edit');
    // Create table structure
    $table = array(
        'id' => ''
        , 'class' => ''
        , 'rows' => array()
        , 'columns' => array()
    );
    $titles = array('Name', 'Manufacturer', 'Model Number', 'Serial Number', 'Class', 'Induction Required', 'Acquired', 'Released');
    if ($staff) {
        $titles = array_merge($titles, array('Purchase Price', 'Depreciation Schedule', 'Recovered Cost'));
    }
    $titles[] = 'Owner';
    if ($staff) {
        $titles = array_merge($titles, array('Created By', 'Created'));
    }
    $titles[] = 'Notes';
    foreach ($titles as $title) {
        $table['columns'][] = array('title' => $title);
    }
    // Loop through tool data
    foreach (tool_data($opts) as $tool) {
        $row = array();
        $row[] = crm_escape($tool['tool_name']);
        $row[] = crm_escape($tool['tool_manufacturer']);
        $row[] = crm_escape($tool['tool_modelNum']);
        $row[] = crm_escape($tool['tool_serialNum']);
        $row[] = crm_escape($tool['tool_class']);
        $row[] = $tool['tool_inductionRequired'] ? 'Yes' : 'No';
        $row[] = crm_escape($tool['tool_acquiredDate']);
        $row[] = crm_escape($tool['tool_releasedDate']);
        if ($staff) {
            $row[] = crm_escape($tool['tool_purchasePrice']);
            $row[] = crm_escape($tool['tool_deprecSched']);
            $row[] = crm_escape($tool['tool_recoveredCost']);
        }
        $row[] = tool_contact_cell($tool['tool_owner'], $export);
        if ($staff) {
            $row[] = tool_contact_cell($tool['tool_createdBy'], $export);
            $row[] = crm_escape($tool['tool_created']);
        }
        $row[] = crm_escape($tool['tool_notes']);
        $table['rows'][] = $row;
    }
    return $table;
}

// Forms ///////////////////////////////////////////////////////////////////////

/**
 * @param $tool The tool to fill the fields from, or an empty array.
 * @return The form fields for a tool.
 */
function tool_form_fields ($tool = array()) {
    $value = function ($field, $default = '') use ($tool) {
        return array_key_exists($field, $tool) ? $tool[$field] : $default;
    };
    $owner = $value('tool_owner', '');
    return array(
        array('type' => 'text', 'label' => 'Tool Name', 'name' => 'tool_name', 'class' => 'focus', 'value' => $value('tool_name'))
        , array('type' => 'text', 'label' => 'Manufacturer', 'name' => 'tool_manufacturer', 'value' => $value('tool_manufacturer'))
        , array('type' => 'text', 'label' => 'Model Number', 'name' => 'tool_modelNum', 'value' => $value('tool_modelNum'))
        , array('type' => 'text', 'label' => 'Serial Number', 'name' => 'tool_serialNum', 'value' => $value('tool_serialNum'))
        , array('type' => 'text', 'label' => 'Tool Class', 'name' => 'tool_class', 'value' => $value('tool_class'))
        , array('type' => 'checkbox', 'label' => 'Induction Required?', 'name' => 'tool_inductionRequired', 'checked' => (bool)$value('tool_inductionRequired', false))
        , array('type' => 'text', 'label' => 'Acquired Date', 'name' => 'tool_acquiredDate', 'value' => $value('tool_acquiredDate', date('Y-m-d')), 'class' => 'date')
        , array('type' => 'text', 'label' => 'Released Date', 'name' => 'tool_releasedDate', 'value' => $value('tool_releasedDate'), 'class' => 'date')
        , array('type' => 'text', 'label' => 'Purchase Price', 'name' => 'tool_purchasePrice', 'value' => $value('tool_purchasePrice'))
        , array('type' => 'text', 'label' => 'Depreciation Schedule', 'name' => 'tool_deprecSched', 'value' => $value('tool_deprecSched'))
        , array('type' => 'text', 'label' => 'Recovered Cost', 'name' => 'tool_recoveredCost', 'value' => $value('tool_recoveredCost'))
        , array('type' => 'text', 'label' => 'Owner', 'name' => 'tool_owner', 'autocomplete' => 'tool_contact'
            , 'value' => empty($owner) ? '' : $owner
            , 'description' => empty($owner) ? '' : contact_plain_name($owner))
        , array('type' => 'text', 'label' => 'Notes', 'name' => 'tool_notes', 'value' => $value('tool_notes'))
    );
}

/**
 * @return The form structure for adding a tool.
 */
function tool_add_form () {
    // Ensure user is allowed to edit tools
    if (!user_access('tool_edit')) {
        return null;
    }
    $fields = tool_form_fields();
    $fields[] = array('type' => 'submit', 'value' => 'Add');
    return array(
        'type' => 'form'
        , 'method' => 'post'
        , 'command' => 'tool_add'
        , 'fields' => array(
            array(
                'type' => 'fieldset'
                , 'label' => 'Add tool'
                , 'fields' => $fields
            )
        )
    );
}

/**
 * Returns the form structure for editing a tool.
 * @param $tool_id The tool_id of the tool to edit.
 * @return The form structure.
 */
function tool_edit_form ($tool_id) {
    // Ensure user is allowed to edit tools
    if (!user_access('tool_edit')) {
        return null;
    }
    // Get tool data
    $tool = empty($tool_id) ? array() : crm_get_one('tool', array('tool_id' => $tool_id));
    if (empty($tool)) {
        return null;
    }
    $fields = tool_form_fields($tool);
    $fields[] = array('type' => 'submit', 'value' => 'Save');
    return array(
        'type' => 'form'
        , 'method' => 'post'
        , 'command' => 'tool_edit'
        , 'hidden' => array(
            'tool_id' => $tool['tool_id']
        )
        , 'fields' => array(
            array(
                'type' => 'fieldset'
                , 'label' => 'Edit Tool'
                , 'fields' => $fields
            )
        )
    );
}

/**
 * Return the delete tool form structure.
 * @param $tool_id The tool_id of the tool to delete.
 * @return The form structure.
 */
function tool_delete_form ($tool_id) {
    // Ensure user is allowed to delete tools
    if (!user_access('tool_delete')) {
        return null;
    }
    $tool = empty($tool_id) ? array() : crm_get_one('tool', array('tool_id' => $tool_id));
    if (empty($tool)) {
        return null;
    }
    // Create form structure
    return array(
        'type' => 'form'
        , 'method' => 'post'
        , 'command' => 'tool_delete'
        , 'hidden' => array(
            'tool_id' => $tool['tool_id']
        )
        , 'fields' => array(
            array(
                'type' => 'fieldset'
                , 'label' => 'Delete Tool'
                , 'fields' => array(
                    array(
                        'type' => 'message'
                        , 'value' => '<p>Are you sure you want to delete ' . tool_description($tool['tool_id']) . '? This cannot be undone.</p>'
                    )
                    , array(
                        'type' => 'submit'
                        , 'value' => 'Delete'
                    )
                )
            )
        )
    );
}

/**
 * @return the form structure for a tool import form.
 */
function tool_import_form () {
    if (!user_access('tool_edit')) {
        return null;
    }
    return array(
        'type' => 'form'
        , 'method' => 'post'
        , 'enctype' => 'multipart/form-data'
        , 'command' => 'tool_import'
        , 'fields' => array(
            array(
                'type' => 'message'
                , 'value' => '<p>To import tools, upload a csv.  The csv should have a header row with the following fields:</p>
                <ul>
                <li>Tool Name (required)</li>
                <li>Manufacturer</li>
                <li>Model Number</li>
                <li>Serial Number</li>
                <li>Tool Class</li>
                <li>Induction Required (1/0 for Y/N)</li>
                <li>Acquired Date (YYYY-MM-DD)</li>
                <li>Released Date (YYYY-MM-DD)</li>
                <li>Purchase Price</li>
                <li>Depreciation Schedule</li>
                <li>Recovered Cost</li>
                <li>Owner (the owner\'s email address)</li>
                <li>Notes</li>
                </ul>
                <p>Column names are not case-sensitive, and spaces and punctuation are ignored.</p>'
            )
            , array(
                'type' => 'file'
                , 'label' => 'CSV File'
                , 'name' => 'tool-file'
            )
            , array(
                'type' => 'submit'
                , 'value' => 'Import'
            )
        )
    );
}

// Request handlers ////////////////////////////////////////////////////////////

/**
 * @param $tool_id A tool id to include, or empty for a new tool.
 * @return A tool structure from the posted form; an unticked checkbox is not posted.
 */
function tool_from_post ($tool_id = '') {
    $tool = array();
    foreach (array_keys(tool_field_labels()) as $field) {
        $tool[$field] = isset($_POST[$field]) ? $_POST[$field] : '';
    }
    $tool['tool_inductionRequired'] = empty($_POST['tool_inductionRequired']) ? '0' : '1';
    if (!empty($tool_id)) {
        $tool['tool_id'] = $tool_id;
    }
    return $tool;
}

/**
 * Handle tool add request.
 * @return The url to display on completion.
 */
function command_tool_add() {
    // Verify permissions
    if (!user_access('tool_edit')) {
        error_register('Permission denied: tool_edit');
        return crm_url('tools');
    }
    if (!tool_save(tool_from_post())) {
        return crm_url('tools&tab=add');
    }
    return crm_url('tools');
}

/**
 * Handle tool update request.
 * @return The url to display on completion.
 */
function command_tool_edit() {
    $tool_id = isset($_POST['tool_id']) ? (int)$_POST['tool_id'] : 0;
    // Verify permissions
    if (!user_access('tool_edit')) {
        error_register('Permission denied: tool_edit');
        return crm_url('tool&tool_id=' . $tool_id);
    }
    if (empty($tool_id)) {
        error_register('Tool not found');
        return crm_url('tools');
    }
    // Save tool
    tool_save(tool_from_post($tool_id));
    return crm_url('tool&tool_id=' . $tool_id);
}

/**
 * Handle delete tool request.
 * @return The url to display on completion.
 */
function command_tool_delete() {
    // Verify permissions
    if (!user_access('tool_delete')) {
        error_register('Permission denied: tool_delete');
        return crm_url('tools');
    }
    tool_delete(array('tool_id' => isset($_POST['tool_id']) ? (int)$_POST['tool_id'] : 0));
    return crm_url('tools');
}

/**
 * Handle tool import request.
 * @return The url to display on completion.
 */
function command_tool_import () {
    if (!user_access('tool_edit')) {
        error_register('Permission denied: tool_edit');
        return crm_url('tools');
    }
    if (!array_key_exists('tool-file', $_FILES) || empty($_FILES['tool-file']['tmp_name'])) {
        error_register('No tool file uploaded');
        return crm_url('tools&tab=import');
    }
    $csv = file_get_contents($_FILES['tool-file']['tmp_name']);
    $data = csv_parse($csv);
    // Map normalised header names to tool columns
    $columns = array();
    foreach (tool_field_labels() as $field => $label) {
        $columns[preg_replace('/[^a-z0-9]/', '', strtolower($label))] = $field;
    }
    $columns['owneremail'] = 'tool_owner';
    $columns['depreciationsched'] = 'tool_deprecSched';
    $row_cntr = 0;
    $added = 0;
    foreach ($data as $csv_row) {
        $row_cntr++;
        // Header names are not case-sensitive; spaces and punctuation are ignored
        $tool = array();
        foreach ($csv_row as $key => $value) {
            $name = preg_replace('/[^a-z0-9]/', '', strtolower($key));
            if (array_key_exists($name, $columns)) {
                $tool[$columns[$name]] = $value;
            }
        }
        // The owner is given by email address
        if (!empty($tool['tool_owner'])) {
            $owner = crm_db_select("SELECT `cid` FROM `contact` WHERE `email`=?", array(trim($tool['tool_owner'])));
            if (empty($owner)) {
                error_register("Skipping row <b>$row_cntr</b>: no contact has the owner email " . crm_escape($tool['tool_owner']));
                continue;
            }
            $tool['tool_owner'] = $owner[0]['cid'];
        }
        if (empty($tool['tool_name'])) {
            error_register("Skipping row <b>$row_cntr</b>: Tool Name is required");
            continue;
        }
        // Add tool
        if (tool_save($tool)) {
            $added++;
        }
    }
    message_register("Imported $added tool(s)");
    return crm_url('tools');
}

// Pages ///////////////////////////////////////////////////////////////////////

/**
 * @return An array of pages provided by this module.
 */
function tool_page_list () {
    $pages = array();
    if (user_access('tool_view')) {
        $pages[] = 'tools';
        $pages[] = 'tool';
    }
    return $pages;
}

/**
 * Page hook. Adds tool module content to a page before it is rendered.
 * @param &$page_data Reference to data about the page being rendered.
 * @param $page_name The name of the page being rendered.
 * @param $options The array of options passed to theme('page').
 */
function tool_page (&$page_data, $page_name, $options) {
    switch ($page_name) {
        case 'tools':
            if (!user_access('tool_view')) {
                return;
            }
            // Set page title
            page_set_title($page_data, 'Tool Inventory');
            // Add view, add and import tabs
            page_add_content_top($page_data, theme('table', crm_get_table('tool')), 'View');
            if (user_access('tool_edit')) {
                page_add_content_top($page_data, theme('form', crm_get_form('tool_add')), 'Add');
                page_add_content_top($page_data, theme('form', crm_get_form('tool_import')), 'Import');
            }
            break;
        case 'tool':
            // Capture tool id
            $tool_id = isset($options['tool_id']) ? $options['tool_id'] : '';
            if (empty($tool_id) || !user_access('tool_view') || !crm_get_one('tool', array('tool_id' => $tool_id))) {
                return;
            }
            // Set page title
            page_set_title($page_data, tool_description($tool_id));
            // Add view tab
            $view_content = '<h3>Tool Info</h3>';
            $view_content .= theme('table_vertical', crm_get_table('tool_detail', array('tool_id' => $tool_id)));
            page_add_content_top($page_data, $view_content, 'View');
            // Add edit tab
            if (user_access('tool_edit')) {
                page_add_content_top($page_data, theme('form', crm_get_form('tool_edit', $tool_id)), 'Edit');
            }
            break;
    }
}

// Themeing ////////////////////////////////////////////////////////////////////

/**
 * Theme a tool name.
 * @param $tool The tool data structure or tool_id.
 * @param $link True if the name should be a link (default: false).
 * @param $path The path that should be linked to.  The tool_id will always be added
 *   as a parameter.
 * @return the name, escaped for html.
 */
function theme_tool_name ($tool, $link = false, $path = 'tool') {
    if (!is_array($tool)) {
        $tool = crm_get_one('tool', array('tool_id'=>$tool));
    }
    if (empty($tool)) {
        return '';
    }
    $tool_name = crm_escape($tool['tool_name']);
    if ($link) {
        $url_opts = array('query' => array('tool_id' => $tool['tool_id']));
        $tool_name = crm_link($tool_name, $path, $url_opts);
    }
    return $tool_name;
}
