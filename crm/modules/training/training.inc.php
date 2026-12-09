<?php

/*
    Copyright 2009-2026 Edward L. Platt <ed@elplatt.com>
    Copyright 2013-2026 Micahel Roach <https://github.com/FlinchyMcFlincherson>
    Copyright 2013-2026 Chris Murray <chris.f.murray@hotmail.co.uk>
    
    This file is part of the Seltzer CRM Project
    training.inc.php - training tracking module
    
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
function training_revision () {
    return 2;
}

/**
 * @return An array of the permissions provided by this module.
 */
function training_permissions () {
    return array(
        'training_view'
        , 'training_edit'
        , 'training_delete'
    );
}

/**
 * Install or upgrade this module.
 * @param $old_revision The last installed revision of this module, or 0 if the
 *   module has never been installed.
 */
function training_install($old_revision = 0) {
    global $db_connect;
    if ($old_revision < 1) {
        $sql = "
            CREATE TABLE IF NOT EXISTS `training_course` (
                `course_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT
                , `course_name` varchar(255) NOT NULL
                , `course_description` varchar(255) NOT NULL
                , `course_owner` mediumint(8) NOT NULL
                , `course_createdBy` mediumint(8) NOT NULL
                , `course_created` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
                , PRIMARY KEY (`course_id`)
            ) ENGINE=MyISAM DEFAULT CHARSET=utf8 AUTO_INCREMENT=1;
        ";
        $res = mysqli_query($db_connect, $sql);
        if (!$res) crm_error(mysqli_error($db_connect));
        // Create lookup table for member training history records
        $sql = "
            CREATE TABLE IF NOT EXISTS `training_history` (
                `thid` mediumint(8) unsigned NOT NULL AUTO_INCREMENT
                , `course_id` mediumint(8) unsigned NOT NULL
                , `cid` mediumint(8) unsigned NOT NULL
                , `completed` date DEFAULT NULL
                , `instructor` mediumint(8) unsigned NOT NULL
                , PRIMARY KEY (`thid`)
            ) ENGINE=MyISAM DEFAULT CHARSET=utf8 AUTO_INCREMENT=1;
        ";
        $res = mysqli_query($db_connect, $sql);
        if (!$res) crm_error(mysqli_error($db_connect));
        // Set default permissions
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
            'director' => array('training_view', 'training_edit', 'training_delete')
            , 'webAdmin' => array('training_view', 'training_edit', 'training_delete')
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
            ALTER TABLE `training_course` ENGINE=InnoDB, CONVERT TO CHARACTER SET utf8mb4;
        ";
        $res = mysqli_query($db_connect, $sql);
        if (!$res) crm_error(mysqli_error($db_connect));
        $sql = "
            ALTER TABLE `training_history` ENGINE=InnoDB, CONVERT TO CHARACTER SET utf8mb4;
        ";
        $res = mysqli_query($db_connect, $sql);
        if (!$res) crm_error(mysqli_error($db_connect));
    }
}

// Utility functions ///////////////////////////////////////////////////////////

/**
 * Generate a descriptive string for a single training course.
 * @param $course_id The course_id of the training course to describe.
 * @return The description, escaped for html.
 */
function training_course_description ($course_id) {
    // Get training data
    $course = (user_access('training_view') && !empty($course_id)) ? crm_get_one('training_course', array('course_id' => $course_id)) : array();
    if (empty($course)) {
        return '';
    }
    // Construct description
    $description = 'Training Course: ' . $course['course_name'];
    if ($course['course_description'] !== '') {
        $description .= ' - ' . $course['course_description'];
    }
    return crm_escape($description);
}

/**
 * Generate a descriptive string for a single training record.
 * @param $thid The thid of the training record to describe.
 * @return The description, escaped for html.
 */
function training_history_description ($thid) {
    // Get training data
    $record = (user_access('training_view') && !empty($thid)) ? crm_get_one('training_history', array('thid' => $thid)) : array();
    if (empty($record)) {
        return '';
    }
    // Construct description
    $description = 'Training Record: ' . contact_plain_name($record['cid']) . ' - ' . $record['course_name'];
    if (!empty($record['completed'])) {
        $description .= ' - ' . $record['completed'];
    }
    return crm_escape($description);
}

/**
 * @param $date A date string.
 * @return true if $date is a real date in the format YYYY-MM-DD.
 */
function training_date_valid ($date) {
    $date = (string)$date;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    list($year, $month, $day) = array_map('intval', explode('-', $date));
    return checkdate($month, $day, $year);
}

/**
 * Check an optional contact id.
 * @param $cid A contact id, or blank/0 for none.
 * @return The contact id as a string, '0' for none, or false if no such contact.
 */
function training_contact_id ($cid) {
    $cid = trim((string)$cid);
    if ($cid === '' || $cid === '0') {
        return '0';
    }
    if (!ctype_digit($cid) || !crm_get_one('contact', array('cid' => $cid))) {
        return false;
    }
    return $cid;
}

/**
 * @return An array mapping course ids to escaped course names, for a select field.
 */
function training_course_options () {
    $options = array();
    foreach (training_course_data() as $course) {
        $options[$course['course_id']] = crm_escape($course['course_name']);
    }
    return $options;
}

// DB to Object mapping ////////////////////////////////////////////////////////

/**
 * Return data for one or more training courses.
 * @param $opts An associative array of options, possible keys are:
 *   'course_id' If specified, returns a single training course with the matching id,
 *   'name' If specified, returns the course with this name.
 * @return An array with each element representing a training course.
 */
function training_course_data ($opts = array()) {
    $params = array();
    // Construct query for training courses
    $sql = "
        SELECT *
        FROM `training_course`
        WHERE 1
    ";
    if (!empty($opts['course_id'])) {
        $sql .= "
            AND `training_course`.`course_id`=?
        ";
        $params[] = (string)$opts['course_id'];
    }
    if (isset($opts['name'])) {
        $sql .= "
            AND `training_course`.`course_name`=?
        ";
        $params[] = (string)$opts['name'];
    }
    $sql .= "
        ORDER BY `course_name`, `course_id` ASC
    ";
    return crm_db_select($sql, $params);
}

/**
 * Return data for one or more training records.
 * @param $opts An associative array of options, possible keys are:
 *   'thid' If specified, returns a single training record with the matching id;
 *   'cid' If specified, returns all training records for the contact (or array of contacts);
 *   'course_id' If specified, returns all training records for the course.
 * @return An array with each element representing a single training record,
 *   including the name of its course.
 */
function training_history_data ($opts = array()) {
    $params = array();
    // Query database
    $sql = "
        SELECT
        `training_history`.`thid`
        , `training_history`.`course_id`
        , `training_history`.`cid`
        , `training_history`.`completed`
        , `training_history`.`instructor`
        , IFNULL(`training_course`.`course_name`, '') AS `course_name`
        FROM `training_history`
        LEFT JOIN `training_course` ON `training_course`.`course_id`=`training_history`.`course_id`
        WHERE 1
    ";
    if (!empty($opts['thid'])) {
        $sql .= "
            AND `training_history`.`thid`=?
        ";
        $params[] = (string)$opts['thid'];
    }
    if (isset($opts['cid'])) {
        if (is_array($opts['cid'])) {
            if (empty($opts['cid'])) {
                return array();
            }
            $sql .= "
                AND `training_history`.`cid` IN (?" . str_repeat(', ?', count($opts['cid']) - 1) . ")
            ";
            foreach ($opts['cid'] as $cid) {
                $params[] = (string)$cid;
            }
        } else if ($opts['cid'] !== '') {
            $sql .= "
                AND `training_history`.`cid`=?
            ";
            $params[] = (string)$opts['cid'];
        }
    }
    if (!empty($opts['course_id'])) {
        $sql .= "
            AND `training_history`.`course_id`=?
        ";
        $params[] = (string)$opts['course_id'];
    }
    $sql .= "
        ORDER BY `training_history`.`completed` DESC, `training_history`.`thid` DESC
    ";
    return crm_db_select($sql, $params);
}

/**
 * Implementation of hook_data_alter().
 * @param $type The type of the data being altered.
 * @param $data An array of structures of the given $type.
 * @param $opts An associative array of options.
 * @return An array of modified structures.
 */
function training_data_alter ($type, $data = array(), $opts = array()) {
    switch ($type) {
        case 'contact':
            // Get cids of all contacts passed into $data
            $cids = array();
            foreach ($data as $contact) {
                $cids[] = $contact['cid'];
            }
            // Create a map from cid to an array of training structures
            $cid_to_trainings = array();
            foreach (training_history_data(array('cid' => $cids)) as $training) {
                $cid_to_trainings[$training['cid']][] = $training;
            }
            // Add training structures to the contact structures
            foreach ($data as $i => $contact) {
                if (array_key_exists($contact['cid'], $cid_to_trainings)) {
                    $data[$i]['trainings'] = $cid_to_trainings[$contact['cid']];
                }
            }
            break;
    }
    return $data;
}

/**
 * Save a training course structure. If $training_course has a 'course_id' element, an existing course will
 * be updated, otherwise a new course will be created.
 * @param $training_course The training course structure
 * @return The training course structure as it now exists in the database, or null on failure.
 */
function training_course_save ($training_course) {
    $course_id = empty($training_course['course_id']) ? '' : (string)$training_course['course_id'];
    if ($course_id !== '' && !crm_get_one('training_course', array('course_id' => $course_id))) {
        error_register('Training course not found');
        return null;
    }
    // Check values
    $name = trim(isset($training_course['course_name']) ? (string)$training_course['course_name'] : '');
    $description = trim(isset($training_course['course_description']) ? (string)$training_course['course_description'] : '');
    $owner = training_contact_id(isset($training_course['course_owner']) ? $training_course['course_owner'] : '');
    $errors = array();
    if ($name === '') {
        $errors[] = 'name is required';
    } else if (strlen($name) > 255) {
        $errors[] = 'name must be 255 characters or fewer';
    } else {
        foreach (training_course_data(array('name' => $name)) as $other) {
            if ($other['course_id'] != $course_id) {
                $errors[] = 'there is already a course called ' . crm_escape($name);
                break;
            }
        }
    }
    if (strlen($description) > 255) {
        $errors[] = 'description must be 255 characters or fewer';
    }
    if ($owner === false) {
        $errors[] = 'owner not found';
    }
    if (!empty($errors)) {
        foreach ($errors as $error) {
            error_register('Training course not saved: ' . $error);
        }
        return null;
    }
    if ($course_id !== '') {
        // Update existing training course
        crm_db_execute("
            UPDATE `training_course`
            SET `course_name`=?, `course_description`=?, `course_owner`=?
            WHERE `course_id`=?
        ", array($name, $description, $owner, $course_id));
        message_register('Training course updated');
    } else {
        // Insert new training course
        crm_db_execute("
            INSERT INTO `training_course`
            (`course_name`, `course_description`, `course_owner`, `course_createdBy`, `course_created`)
            VALUES
            (?, ?, ?, ?, ?)
        ", array($name, $description, $owner, (string)(int)user_id(), date('Y-m-d H:i:s')));
        $course_id = crm_db_insert_id();
        message_register('Training course added');
    }
    return crm_get_one('training_course', array('course_id' => $course_id));
}

/**
 * Delete a training course. A course with training records is not deleted.
 * @param $training_course The training course data structure to delete, must have a 'course_id' element.
 * @return true if the course was deleted.
 */
function training_course_delete ($training_course) {
    if (empty($training_course['course_id'])) {
        return false;
    }
    $records = count(training_history_data(array('course_id' => $training_course['course_id'])));
    if ($records > 0) {
        error_register("Training course not deleted: $records training record(s) use it. Delete those records first.");
        return false;
    }
    $deleted = crm_db_execute("
        DELETE FROM `training_course`
        WHERE `course_id`=?
    ", array((string)$training_course['course_id']));
    if ($deleted > 0) {
        message_register('Training course deleted.');
    }
    return $deleted > 0;
}

/**
 * Save a training record. If $training has a 'thid' element, an existing record will
 * be updated (its course, completion date and instructor; not its contact),
 * otherwise a new record will be created.
 * @param $training The training record structure
 * @return The training record as it now exists in the database, or null on failure.
 */
function training_save ($training) {
    $thid = empty($training['thid']) ? '' : (string)$training['thid'];
    $existing = array();
    if ($thid !== '') {
        $existing = crm_get_one('training_history', array('thid' => $thid));
        if (empty($existing)) {
            error_register('Training record not found');
            return null;
        }
    }
    // Check values
    $course_id = trim(isset($training['course_id']) ? (string)$training['course_id'] : '');
    $completed = trim(isset($training['completed']) ? (string)$training['completed'] : '');
    $instructor = training_contact_id(isset($training['instructor']) ? $training['instructor'] : '');
    $cid = $thid !== '' ? $existing['cid'] : trim(isset($training['cid']) ? (string)$training['cid'] : '');
    $errors = array();
    if ($thid === '' && ($cid === '' || !ctype_digit($cid) || !crm_get_one('contact', array('cid' => $cid)))) {
        $errors[] = 'member not found';
    }
    if ($course_id === '' || !ctype_digit($course_id) || !crm_get_one('training_course', array('course_id' => $course_id))) {
        $errors[] = 'course not found';
    }
    if ($completed === '') {
        $completed = null;
    } else if (!training_date_valid($completed)) {
        $errors[] = 'completed must be a date in the format YYYY-MM-DD';
    }
    if ($instructor === false) {
        $errors[] = 'instructor not found';
    }
    if (!empty($errors)) {
        foreach ($errors as $error) {
            error_register('Training record not saved: ' . $error);
        }
        return null;
    }
    if ($thid !== '') {
        // Update existing training record
        crm_db_execute("
            UPDATE `training_history`
            SET `course_id`=?, `completed`=?, `instructor`=?
            WHERE `thid`=?
        ", array($course_id, $completed, $instructor, $thid));
        message_register('Training record updated');
    } else {
        // Insert new training record
        crm_db_execute("
            INSERT INTO `training_history`
            (`course_id`, `cid`, `completed`, `instructor`)
            VALUES
            (?, ?, ?, ?)
        ", array($course_id, $cid, $completed, $instructor));
        $thid = crm_db_insert_id();
        message_register('Training record added');
    }
    return crm_get_one('training_history', array('thid' => $thid));
}

/**
 * Delete a training record.
 * @param $training The training data structure to delete, must have a 'thid' element.
 */
function training_delete ($training) {
    if (empty($training['thid'])) {
        return;
    }
    $deleted = crm_db_execute("
        DELETE FROM `training_history`
        WHERE `thid`=?
    ", array((string)$training['thid']));
    if ($deleted > 0) {
        message_register('Training record deleted.');
    }
}

// Autocomplete functions //////////////////////////////////////////////////////

/**
 * Return a list of contacts matching a text fragment, for the training forms.
 * @param $fragment
 */
function training_contact_autocomplete ($fragment) {
    $data = array();
    if (!user_access('training_edit') || strlen(trim((string)$fragment)) < 2) {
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
 * @param $cid A contact id, or 0.
 * @param $export true for plain text.
 * @return The contact's name for a table cell.
 */
function training_contact_cell ($cid, $export) {
    if (empty($cid)) {
        return '';
    }
    $name = theme('contact_name', $cid, !$export);
    return $name === '' ? '(deleted contact)' : $name;
}

/**
 * Return a table structure for a table of training courses.
 * @param $opts The options to pass to training_course_data().
 * @return The table structure.
 */
function training_course_table ($opts = array()) {
    if (!user_access('training_view')) {
        return null;
    }
    if (!is_array($opts)) {
        $opts = array();
    }
    $export = !empty($opts['export']);
    $show_ops = !$export && (user_access('training_edit') || user_access('training_delete'));
    // Get training data
    $data = training_course_data($opts);
    if (count($data) < 1) {
        return array();
    }
    // Initialize table
    $table = array(
        "id" => ''
        , "class" => ''
        , "rows" => array()
        , "columns" => array()
    );
    // Add columns
    foreach (array('Name', 'Description', 'Owner', 'Created By', 'Created') as $title) {
        $table['columns'][] = array("title"=>$title, 'class'=>'', 'id'=>'');
    }
    if ($show_ops) {
        $table['columns'][] = array('title'=>'Ops','class'=>'');
    }
    // Add rows
    foreach ($data as $course) {
        $row = array();
        $name = crm_escape($course['course_name']);
        $row[] = $export ? $name : crm_link($name, 'training_course', array('query' => array('course_id' => $course['course_id'])));
        $row[] = crm_escape($course['course_description']);
        $row[] = training_contact_cell($course['course_owner'], $export);
        $row[] = training_contact_cell($course['course_createdBy'], $export);
        $row[] = crm_escape($course['course_created']);
        if ($show_ops) {
            $ops = array();
            if (user_access('training_edit')) {
                $ops[] = '<a href="' . crm_escape(crm_url('training_course&course_id=' . (int)$course['course_id'] . '&tab=edit')) . '">edit</a>';
            }
            if (user_access('training_delete')) {
                $ops[] = '<a href="' . crm_escape(crm_url('delete&type=training_course&id=' . (int)$course['course_id'])) . '">delete</a>';
            }
            $row[] = join(' ', $ops);
        }
        $table['rows'][] = $row;
    }
    return $table;
}

/**
 * Return a table structure for a table of training records. Users without
 * training_view only see their own records.
 * @param $opts The options to pass to training_history_data().
 * @return The table structure.
 */
function training_history_table ($opts = array()) {
    if (!is_array($opts)) {
        $opts = array();
    }
    // Users who cannot view training only see their own
    if (!user_access('training_view')) {
        if (!user_id()) {
            return array();
        }
        $opts['cid'] = user_id();
    }
    $export = !empty($opts['export']);
    $show_ops = !$export && (user_access('training_edit') || user_access('training_delete'));
    // Get training data
    $data = training_history_data($opts);
    if (count($data) < 1) {
        return array();
    }
    // Get contact info
    $cids = array();
    foreach ($data as $record) {
        $cids[] = $record['cid'];
    }
    $cid_to_contact = crm_map(crm_get_data('contact', array('cid' => $cids)), 'cid');
    // Initialize table
    $table = array(
        "id" => ''
        , "class" => ''
        , "rows" => array()
        , "columns" => array()
    );
    // Add columns
    if ($export) {
        $table['columns'][] = array("title"=>'cid', 'class'=>'', 'id'=>'');
    }
    foreach (array('Name', 'Course', 'Completed', 'Instructor') as $title) {
        $table['columns'][] = array("title"=>$title, 'class'=>'', 'id'=>'');
    }
    if ($show_ops) {
        $table['columns'][] = array('title'=>'Ops','class'=>'');
    }
    // Add rows
    foreach ($data as $record) {
        $row = array();
        if ($export) {
            $row[] = crm_escape($record['cid']);
        }
        $contact = isset($cid_to_contact[$record['cid']]) ? $cid_to_contact[$record['cid']] : array();
        $row[] = empty($contact) ? '(deleted contact)' : theme('contact_name', $contact, !$export);
        $course = crm_escape($record['course_name'] === '' ? '(deleted course)' : $record['course_name']);
        if (!$export && user_access('training_view') && $record['course_name'] !== '') {
            $course = crm_link($course, 'training_course', array('query' => array('course_id' => $record['course_id'])));
        }
        $row[] = $course;
        $row[] = crm_escape($record['completed']);
        $row[] = training_contact_cell($record['instructor'], $export);
        if ($show_ops) {
            $ops = array();
            if (user_access('training_edit')) {
                $ops[] = '<a href="' . crm_escape(crm_url('training_history&thid=' . (int)$record['thid'] . '&tab=edit')) . '">edit</a>';
            }
            if (user_access('training_delete')) {
                $ops[] = '<a href="' . crm_escape(crm_url('delete&type=training_history&id=' . (int)$record['thid'])) . '">delete</a>';
            }
            $row[] = join(' ', $ops);
        }
        $table['rows'][] = $row;
    }
    return $table;
}

/**
 * Return a vertical table structure for one training course.
 * @param $opts Options, must have a 'course_id' element.
 * @return The table structure.
 */
function training_course_detail_table ($opts = array()) {
    if (!user_access('training_view') || empty($opts['course_id'])) {
        return null;
    }
    $course = crm_get_one('training_course', array('course_id' => $opts['course_id']));
    if (empty($course)) {
        return array();
    }
    $table = array(
        'id' => ''
        , 'class' => ''
        , 'columns' => array()
        , 'rows' => array(array())
    );
    $cells = array(
        'Name' => crm_escape($course['course_name'])
        , 'Description' => crm_escape($course['course_description'])
        , 'Owner' => training_contact_cell($course['course_owner'], false)
        , 'Created By' => training_contact_cell($course['course_createdBy'], false)
        , 'Created' => crm_escape($course['course_created'])
        , 'Training Records' => count(training_history_data(array('course_id' => $course['course_id'])))
    );
    foreach ($cells as $title => $cell) {
        $table['columns'][] = array('title' => $title);
        $table['rows'][0][] = $cell;
    }
    return $table;
}

// Forms ///////////////////////////////////////////////////////////////////////

/**
 * @param $course The course to fill the fields from, or an empty array.
 * @return The form fields for a training course.
 */
function training_course_form_fields ($course = array()) {
    $owner = isset($course['course_owner']) ? $course['course_owner'] : '';
    return array(
        array(
            'type' => 'text'
            , 'label' => 'Name'
            , 'name' => 'course_name'
            , 'class' => 'focus'
            , 'value' => isset($course['course_name']) ? $course['course_name'] : ''
        )
        , array(
            'type' => 'text'
            , 'label' => 'Description'
            , 'name' => 'course_description'
            , 'value' => isset($course['course_description']) ? $course['course_description'] : ''
        )
        , array(
            'type' => 'text'
            , 'label' => 'Owner'
            , 'name' => 'course_owner'
            , 'autocomplete' => 'training_contact'
            , 'value' => empty($owner) ? '' : $owner
            , 'description' => empty($owner) ? '' : contact_plain_name($owner)
        )
    );
}

/**
 * Return The form structure for adding a training course.
 */
function training_course_add_form () {
    // Ensure user is allowed to edit training courses
    if (!user_access('training_edit')) {
        return null;
    }
    $fields = training_course_form_fields();
    $fields[] = array('type' => 'submit', 'value' => 'Add');
    return array(
        'type' => 'form'
        , 'method' => 'post'
        , 'command' => 'training_course_add'
        , 'fields' => array(
            array(
                'type' => 'fieldset'
                , 'label' => 'Add Training Course'
                , 'fields' => $fields
            )
        )
    );
}

/**
 * Returns the form structure for editing a training course.
 * @param $course_id The course_id of the course to edit.
 * @return The form structure.
 */
function training_course_edit_form ($course_id) {
    // Ensure user is allowed to edit training courses
    if (!user_access('training_edit')) {
        return null;
    }
    $course = empty($course_id) ? array() : crm_get_one('training_course', array('course_id' => $course_id));
    if (empty($course)) {
        return null;
    }
    $fields = training_course_form_fields($course);
    $fields[] = array('type' => 'submit', 'value' => 'Update');
    return array(
        'type' => 'form'
        , 'method' => 'post'
        , 'command' => 'training_course_edit'
        , 'hidden' => array(
            'course_id' => $course['course_id']
        )
        , 'fields' => array(
            array(
                'type' => 'fieldset'
                , 'label' => 'Edit Training Course'
                , 'fields' => $fields
            )
        )
    );
}

/**
 * Return the delete course form structure.
 * @param $course_id The course_id of the course to delete.
 * @return The form structure.
 */
function training_course_delete_form ($course_id) {
    // Ensure user is allowed to delete training courses
    if (!user_access('training_delete')) {
        return null;
    }
    $course = empty($course_id) ? array() : crm_get_one('training_course', array('course_id' => $course_id));
    if (empty($course)) {
        return null;
    }
    $message = '<p>Are you sure you want to delete the training course "' . training_course_description($course['course_id']) . '"? This cannot be undone.</p>';
    $records = count(training_history_data(array('course_id' => $course['course_id'])));
    if ($records > 0) {
        $message .= "<p>$records training record(s) use this course, so it cannot be deleted until those records are deleted.</p>";
    }
    return array(
        'type' => 'form'
        , 'method' => 'post'
        , 'command' => 'training_course_delete'
        , 'hidden' => array(
            'course_id' => $course['course_id']
        )
        , 'fields' => array(
            array(
                'type' => 'fieldset'
                , 'label' => 'Delete Training Course'
                , 'fields' => array(
                    array(
                        'type' => 'message'
                        , 'value' => $message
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
 * @return the form structure for a course import form.
 */
function training_course_import_form () {
    if (!user_access('training_edit')) {
        return null;
    }
    return array(
        'type' => 'form'
        , 'method' => 'post'
        , 'enctype' => 'multipart/form-data'
        , 'command' => 'training_course_import'
        , 'fields' => array(
            array(
                'type' => 'message'
                , 'value' => '<p>To import courses, upload a csv.  The csv should have a header row with the following fields:</p>
                <ul>
                <li>Course Name (required)</li>
                <li>Course Description</li>
                <li>Course Owner (the owner\'s email address)</li>
                </ul>
                <p>Rows naming a course that already exists are skipped.</p>'
            )
            , array(
                'type' => 'file'
                , 'label' => 'CSV File'
                , 'name' => 'training-course-file'
            )
            , array(
                'type' => 'submit'
                , 'value' => 'Import'
            )
        )
    );
}

/**
 * @param $record The record to fill the fields from, or an empty array.
 * @return The course, completed and instructor fields for a training record.
 */
function training_history_form_fields ($record = array()) {
    $instructor = isset($record['instructor']) ? $record['instructor'] : '';
    return array(
        array(
            'type' => 'select'
            , 'label' => 'Course'
            , 'name' => 'course_id'
            , 'options' => array('' => '(choose a course)') + training_course_options()
            , 'selected' => isset($record['course_id']) ? $record['course_id'] : ''
        )
        , array(
            'type' => 'text'
            , 'label' => 'Completed'
            , 'name' => 'completed'
            , 'value' => array_key_exists('completed', $record) ? $record['completed'] : date('Y-m-d')
            , 'class' => 'date'
        )
        , array(
            'type' => 'text'
            , 'label' => 'Instructor'
            , 'name' => 'instructor'
            , 'autocomplete' => 'training_contact'
            , 'value' => empty($instructor) ? '' : $instructor
            , 'description' => empty($instructor) ? '' : contact_plain_name($instructor)
        )
    );
}

/**
 * Return the form structure for the add training record form.
 * @param $cid The cid of the contact to add a training record for, or empty
 *   to choose the member on the form.
 * @return The form structure.
 */
function training_history_add_form ($cid = '') {
    // Ensure user is allowed to edit training records
    if (!user_access('training_edit')) {
        return null;
    }
    $form = array(
        'type' => 'form'
        , 'method' => 'post'
        , 'command' => 'training_history_add'
        , 'fields' => array(
            array(
                'type' => 'fieldset'
                , 'label' => 'Add Training Record'
                , 'fields' => array()
            )
        )
    );
    if (!empty($cid)) {
        $form['hidden'] = array('cid' => $cid, 'return' => 'contact');
    } else {
        $form['fields'][0]['fields'][] = array(
            'type' => 'text'
            , 'label' => 'Member'
            , 'name' => 'cid'
            , 'autocomplete' => 'training_contact'
        );
    }
    $form['fields'][0]['fields'] = array_merge($form['fields'][0]['fields'], training_history_form_fields());
    $form['fields'][0]['fields'][] = array('type' => 'submit', 'value' => 'Add');
    return $form;
}

/**
 * Return the form structure for an edit training record form.
 * @param $thid The thid of the training record to edit.
 * @return The form structure.
 */
function training_history_edit_form ($thid) {
    // Ensure user is allowed to edit training
    if (!user_access('training_edit')) {
        return null;
    }
    $record = empty($thid) ? array() : crm_get_one('training_history', array('thid' => $thid));
    if (empty($record)) {
        return null;
    }
    $fields = array(
        array(
            'type' => 'readonly'
            , 'label' => 'Name'
            , 'value' => crm_escape(contact_plain_name($record['cid']))
        )
    );
    $fields = array_merge($fields, training_history_form_fields($record));
    $fields[] = array('type' => 'submit', 'value' => 'Update');
    return array(
        'type' => 'form'
        , 'method' => 'post'
        , 'command' => 'training_history_edit'
        , 'hidden' => array(
            'thid' => $record['thid']
        )
        , 'fields' => array(
            array(
                'type' => 'fieldset'
                , 'label' => 'Edit Training Record'
                , 'fields' => $fields
            )
        )
    );
}

/**
 * Return the delete training record form structure.
 * @param $thid The thid of the training record to delete.
 * @return The form structure.
 */
function training_history_delete_form ($thid) {
    // Ensure user is allowed to delete training records
    if (!user_access('training_delete')) {
        return null;
    }
    $record = empty($thid) ? array() : crm_get_one('training_history', array('thid' => $thid));
    if (empty($record)) {
        return null;
    }
    return array(
        'type' => 'form'
        , 'method' => 'post'
        , 'command' => 'training_history_delete'
        , 'hidden' => array(
            'thid' => $record['thid']
        )
        , 'fields' => array(
            array(
                'type' => 'fieldset'
                , 'label' => 'Delete Training Record'
                , 'fields' => array(
                    array(
                        'type' => 'message'
                        , 'value' => '<p>Are you sure you want to delete the training record "' . training_history_description($record['thid']) . '"? This cannot be undone.</p>'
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

// Request Handlers ////////////////////////////////////////////////////////////

/**
 * @return The posted training course fields.
 */
function training_course_from_post () {
    return array(
        'course_name' => isset($_POST['course_name']) ? $_POST['course_name'] : ''
        , 'course_description' => isset($_POST['course_description']) ? $_POST['course_description'] : ''
        , 'course_owner' => isset($_POST['course_owner']) ? $_POST['course_owner'] : ''
    );
}

/**
 * Handle training course add request.
 * @return The url to display on completion.
 */
function command_training_course_add() {
    // Verify permissions
    if (!user_access('training_edit')) {
        error_register('Permission denied: training_edit');
        return crm_url('trainings');
    }
    $course = training_course_save(training_course_from_post());
    if (empty($course)) {
        return crm_url('trainings&tab=add-course');
    }
    return crm_url('training_course&course_id=' . (int)$course['course_id']);
}

/**
 * Handle training course update request.
 * @return The url to display on completion.
 */
function command_training_course_edit() {
    $course_id = isset($_POST['course_id']) ? (int)$_POST['course_id'] : 0;
    // Verify permissions
    if (!user_access('training_edit')) {
        error_register('Permission denied: training_edit');
        return crm_url('training_course&course_id=' . $course_id);
    }
    if (empty($course_id)) {
        error_register('Training course not found');
        return crm_url('trainings');
    }
    // Save training course
    $course = training_course_from_post();
    $course['course_id'] = $course_id;
    if (!training_course_save($course)) {
        return crm_url('training_course&course_id=' . $course_id . '&tab=edit');
    }
    return crm_url('training_course&course_id=' . $course_id);
}

/**
 * Handle training course delete request.
 * @return The url to display on completion.
 */
function command_training_course_delete() {
    $course_id = isset($_POST['course_id']) ? (int)$_POST['course_id'] : 0;
    // Verify permissions
    if (!user_access('training_delete')) {
        error_register('Permission denied: training_delete');
        return crm_url('training_course&course_id=' . $course_id);
    }
    if (!training_course_delete(array('course_id' => $course_id)) && crm_get_one('training_course', array('course_id' => $course_id))) {
        return crm_url('training_course&course_id=' . $course_id);
    }
    return crm_url('trainings');
}

/**
 * Handle training course import request.
 * @return The url to display on completion.
 */
function command_training_course_import () {
    if (!user_access('training_edit')) {
        error_register('Permission denied: training_edit');
        return crm_url('trainings');
    }
    if (!array_key_exists('training-course-file', $_FILES) || empty($_FILES['training-course-file']['tmp_name'])) {
        error_register('No course file uploaded');
        return crm_url('trainings&tab=import');
    }
    $csv = file_get_contents($_FILES['training-course-file']['tmp_name']);
    $data = csv_parse($csv);
    $row_cntr = 0;
    $added = 0;
    foreach ($data as $csv_row) {
        $row_cntr++;
        // Header names are not case-sensitive; spaces and punctuation are ignored
        $row = array();
        foreach ($csv_row as $key => $value) {
            $row[preg_replace('/[^a-z0-9]/', '', strtolower($key))] = trim($value);
        }
        $course = array(
            'course_name' => isset($row['coursename']) ? $row['coursename'] : ''
            , 'course_description' => isset($row['coursedescription']) ? $row['coursedescription'] : ''
            , 'course_owner' => ''
        );
        if ($course['course_name'] === '') {
            error_register("Skipping row <b>$row_cntr</b>: Course Name is required");
            continue;
        }
        if (training_course_data(array('name' => $course['course_name']))) {
            error_register("Skipping row <b>$row_cntr</b>: course " . crm_escape($course['course_name']) . " already exists");
            continue;
        }
        // The owner is given by email address
        if (!empty($row['courseowner'])) {
            $owner = crm_db_select("SELECT `cid` FROM `contact` WHERE `email`=?", array($row['courseowner']));
            if (empty($owner)) {
                error_register("Skipping row <b>$row_cntr</b>: no contact has the owner email " . crm_escape($row['courseowner']));
                continue;
            }
            $course['course_owner'] = $owner[0]['cid'];
        }
        if (training_course_save($course)) {
            $added++;
        }
    }
    message_register("Imported $added course(s)");
    return crm_url('trainings');
}

/**
 * Handle training record add request.
 * @return The url to display on completion.
 */
function command_training_history_add() {
    $cid = isset($_POST['cid']) ? (int)$_POST['cid'] : 0;
    $from_contact = isset($_POST['return']) && $_POST['return'] === 'contact';
    $return = $from_contact ? crm_url("contact&cid=$cid&tab=training") : crm_url('trainings&tab=records');
    // Verify permissions
    if (!user_access('training_edit')) {
        error_register('Permission denied: training_edit');
        return $return;
    }
    training_save(array(
        'cid' => $cid
        , 'course_id' => isset($_POST['course_id']) ? $_POST['course_id'] : ''
        , 'completed' => isset($_POST['completed']) ? $_POST['completed'] : ''
        , 'instructor' => isset($_POST['instructor']) ? $_POST['instructor'] : ''
    ));
    return $return;
}

/**
 * Handle training record update request.
 * @return The url to display on completion.
 */
function command_training_history_edit() {
    $thid = isset($_POST['thid']) ? (int)$_POST['thid'] : 0;
    // Verify permissions
    if (!user_access('training_edit')) {
        error_register('Permission denied: training_edit');
        return crm_url('training_history&thid=' . $thid);
    }
    $record = empty($thid) ? array() : crm_get_one('training_history', array('thid' => $thid));
    if (empty($record)) {
        error_register('Training record not found');
        return crm_url('trainings&tab=records');
    }
    // Save training record
    $saved = training_save(array(
        'thid' => $thid
        , 'course_id' => isset($_POST['course_id']) ? $_POST['course_id'] : ''
        , 'completed' => isset($_POST['completed']) ? $_POST['completed'] : ''
        , 'instructor' => isset($_POST['instructor']) ? $_POST['instructor'] : ''
    ));
    if (!$saved) {
        return crm_url('training_history&thid=' . $thid . '&tab=edit');
    }
    return crm_url('contact&cid=' . (int)$record['cid'] . '&tab=training');
}

/**
 * Handle training record delete request.
 * @return The url to display on completion.
 */
function command_training_history_delete() {
    $thid = isset($_POST['thid']) ? (int)$_POST['thid'] : 0;
    // Verify permissions
    if (!user_access('training_delete')) {
        error_register('Permission denied: training_delete');
        return crm_url('training_history&thid=' . $thid);
    }
    $record = empty($thid) ? array() : crm_get_one('training_history', array('thid' => $thid));
    training_delete(array('thid' => $thid));
    if (!empty($record)) {
        return crm_url('contact&cid=' . (int)$record['cid'] . '&tab=training');
    }
    return crm_url('trainings&tab=records');
}

// Pages ///////////////////////////////////////////////////////////////////////

/**
 * @return An array of pages provided by this module.
 */
function training_page_list () {
    $pages = array();
    if (user_access('training_view')) {
        $pages[] = 'trainings';
        $pages[] = 'training_course';
        $pages[] = 'training_history';
    }
    return $pages;
}

/**
 * Page hook. Adds module content to a page before it is rendered.
 * @param &$page_data Reference to data about the page being rendered.
 * @param $page_name The name of the page being rendered.
 * @param $options The array of options passed to theme('page').
 */
function training_page (&$page_data, $page_name, $options) {
    switch ($page_name) {
        case 'contact':
            // Capture contact cid
            $cid = isset($options['cid']) ? $options['cid'] : '';
            if (empty($cid)) {
                return;
            }
            // Add training tab
            if (user_access('training_view') || $cid == user_id()) {
                $trainings = theme('table', crm_get_table('training_history', array('cid' => $cid)));
                if (user_access('training_edit')) {
                    $trainings .= theme('form', crm_get_form('training_history_add', $cid));
                }
                page_add_content_bottom($page_data, $trainings, 'Training');
            }
            break;
        case 'trainings':
            if (!user_access('training_view')) {
                return;
            }
            page_set_title($page_data, 'Training');
            page_add_content_top($page_data, '<h3>Courses</h3>' . theme('table', crm_get_table('training_course')), 'View');
            page_add_content_top($page_data, theme('table', crm_get_table('training_history', array('join'=>array('contact', 'member'), 'show_export'=>true))), 'Records');
            if (user_access('training_edit')) {
                page_add_content_top($page_data, theme('form', crm_get_form('training_course_add')), 'Add Course');
                page_add_content_top($page_data, theme('form', crm_get_form('training_history_add')), 'Add Record');
                page_add_content_top($page_data, theme('form', crm_get_form('training_course_import')), 'Import');
            }
            break;
        case 'training_course':
            // Capture course id
            $course_id = isset($options['course_id']) ? $options['course_id'] : '';
            if (empty($course_id) || !user_access('training_view') || !crm_get_one('training_course', array('course_id' => $course_id))) {
                return;
            }
            // Set page title
            page_set_title($page_data, training_course_description($course_id));
            // Add view tab
            $view = theme('table_vertical', crm_get_table('training_course_detail', array('course_id' => $course_id)));
            $view .= '<h3>Training Records</h3>';
            $view .= theme('table', crm_get_table('training_history', array('course_id' => $course_id)));
            page_add_content_top($page_data, $view, 'View');
            // Add edit tab
            if (user_access('training_edit')) {
                page_add_content_top($page_data, theme('form', crm_get_form('training_course_edit', $course_id)), 'Edit');
            }
            break;
        case 'training_history':
            // Capture training record id
            $thid = isset($options['thid']) ? $options['thid'] : '';
            if (empty($thid) || !user_access('training_view') || !crm_get_one('training_history', array('thid' => $thid))) {
                return;
            }
            // Set page title
            page_set_title($page_data, training_history_description($thid));
            // Add view tab
            page_add_content_top($page_data, theme('table', crm_get_table('training_history', array('thid' => $thid))), 'View');
            // Add edit tab
            if (user_access('training_edit')) {
                page_add_content_top($page_data, theme('form', crm_get_form('training_history_edit', $thid)), 'Edit');
            }
            break;
    }
}
