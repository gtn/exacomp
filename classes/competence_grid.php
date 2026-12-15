<?php
// This file is part of Exabis Competence Grid
//
// (c) 2016 GTN - Global Training Network GmbH <office@gtn-solutions.com>
//
// Exabis Competence Grid is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// This script is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
// You can find the GNU General Public License at <http://www.gnu.org/licenses/>.

// This copyright notice MUST APPEAR in all copies of the script!

namespace block_exacomp;

defined('MOODLE_INTERNAL') || die();

require_once __DIR__ . '/../inc.php';

class competence_grid {
    /**
     * Returns an SQL filter for regular descriptors and permitted student descriptors.
     *
     * @param int $courseid Course ID.
     * @param string $alias Descriptor table alias.
     * @param int $teacherstudentid Selected student in the teacher's individual overview, or 0.
     * @return string SQL condition for the descriptor table.
     */
    public static function get_student_descriptor_filter_sql($courseid, string $alias = 'd', int $teacherstudentid = 0): string {
        global $USER;

        // Exclude personal descriptors when the feature is disabled.
        if (!get_config('exacomp', 'enable_personal_descriptors')) {
            return " {$alias}.studentid IN (0) ";
        }

        $studentids = [0];
        if ($courseid > 0 && !block_exacomp_is_teacher($courseid)) {
            $studentids[] = (int)$USER->id;
        } else if ($courseid > 0 && $teacherstudentid > 0) {
            // Include personal descriptors only for an enrolled student in the teacher's individual overview.
            $context = \context_course::instance($courseid);

            if (is_enrolled($context, $teacherstudentid, 'block/exacomp:student')
                && !block_exacomp_is_teacher($context, $teacherstudentid)) {
                $studentids[] = $teacherstudentid;
            }
        }

        return " {$alias}.studentid IN (" . join(',', $studentids) . ") ";
    }

    /**
     * @return int id of the student who owns the student descriptor, 0 for all other descriptors
     */
    public static function get_descriptor_studentid(object $descriptor): int {
        global $DB;

        // the descriptor lists are loaded with the field studentid, only descriptors from other sources need a query
        if (isset($descriptor->studentid)) {
            return (int)$descriptor->studentid;
        }

        static $studentids = [];
        $studentids[$descriptor->id] ??= (int)$DB->get_field(BLOCK_EXACOMP_DB_DESCRIPTORS, 'studentid', ['id' => $descriptor->id]);

        return $studentids[$descriptor->id];
    }

    /**
     * Creates a descriptor in the topic, which belongs to the current user and is hidden for all other students.
     */
    public static function add_student_descriptor($courseid, $topicid, string $title, int $niveauid = 0): descriptor {
        global $DB, $USER;

        //add student descriptor only if student descriptors are enabled
        if (!get_config('exacomp', 'enable_personal_descriptors')) {
            throw new \block_exacomp_permission_exception('Personal competencies are disabled');
        }

        // Course capabilities alone do not guarantee enrolment.
        if (!is_enrolled(\context_course::instance($courseid), $USER)) {
            throw new \block_exacomp_permission_exception('Student is not enrolled in the course');
        }

        // teachers never get student descriptors in the competence grid, so their own ones would be invisible for them
        if (!block_exacomp_is_student($courseid)) {
            throw new \block_exacomp_permission_exception('Only students can add student descriptors');
        }

        if (!$DB->record_exists(BLOCK_EXACOMP_DB_COURSETOPICS, ['courseid' => $courseid, 'topicid' => $topicid])) {
            throw new \block_exacomp_permission_exception('No course topic');
        }

        // A course topic may still be hidden from the student.
        $topic = topic::get($topicid);
        if (!$topic || !block_exacomp_is_topic_visible($courseid, $topic, $USER->id)) {
            throw new \block_exacomp_permission_exception('Topic is not visible');
        }

        // Use the same available levels as the subject's level selector. A level is optional when all levels are displayed.
        if ($niveauid !== 0) {
            $niveaus = block_exacomp_get_niveaus_for_subject($topic->subjid);

            if (!isset($niveaus[$niveauid]) || !block_exacomp_is_niveau_visible($courseid, $topicid, $USER->id, $niveauid)) {
                throw new \block_exacomp_permission_exception('Invalid difficulty level');
            }
        }

        // Reject empty titles and enforce the database field length.
        $title = trim($title);
        if ($title === '' || \core_text::strlen($title) > 1333) {
            throw new \invalid_parameter_exception('Invalid descriptor title');
        }

        return descriptor::insertInCourse($courseid, [
            'topicid' => $topicid,
            'title' => $title,
            'studentid' => $USER->id,
            'niveauid' => $niveauid ?: null,
        ]);
    }

    /**
     * Teachers don't get student descriptors in the competence grid,
     * the competence profile of a student uses this function to add them.
     *
     * @return descriptor[]
     */
    public static function get_student_descriptors($courseid, $studentid): array {
        return descriptor::get_objects_sql("
            -- distinct, because the relation tables have no unique key and can contain an entry twice
            SELECT DISTINCT d.id, d.title, d.source, d.niveauid, dt.topicid, d.profoundness, d.parentid, d.sorting, d.studentid
            FROM {" . BLOCK_EXACOMP_DB_DESCRIPTORS . "} d
            JOIN {" . BLOCK_EXACOMP_DB_DESCTOPICS . "} dt ON dt.descrid = d.id
            JOIN {" . BLOCK_EXACOMP_DB_COURSETOPICS . "} ct ON ct.topicid = dt.topicid AND ct.courseid = ?
            WHERE d.studentid = ? AND d.parentid = 0
            ORDER BY d.sorting
        ", [$courseid, $studentid]);
    }

    /**
     * Student descriptors are personal data, so they get deleted together with the other data of the user.
     */
    public static function delete_student_descriptors($studentid, ?int $courseid = null): void {
        global $DB;

        if ($courseid === null) {
            // Whole-user cleanup includes all personal descriptors.
            $descriptorids = $DB->get_fieldset_select(
                BLOCK_EXACOMP_DB_DESCRIPTORS, 'id', 'studentid = ?', [$studentid]
            );
        } else {
            // Restrict privacy deletion to descriptors associated with the course.
            // Descriptors shared through the same topic are deleted globally.
            $descriptorids = $DB->get_fieldset_sql("
            SELECT DISTINCT d.id
            FROM {" . BLOCK_EXACOMP_DB_DESCRIPTORS . "} d
            JOIN {" . BLOCK_EXACOMP_DB_DESCTOPICS . "} dt ON dt.descrid = d.id
            JOIN {" . BLOCK_EXACOMP_DB_COURSETOPICS . "} ct ON ct.topicid = dt.topicid
            WHERE d.studentid = ? AND ct.courseid = ?", [$studentid, $courseid]);
        }
        if (!$descriptorids) {
            return;
        }

        list($insql, $params) = $DB->get_in_or_equal($descriptorids);
        $DB->delete_records_select(BLOCK_EXACOMP_DB_DESCTOPICS, "descrid $insql", $params);
        $DB->delete_records_select(BLOCK_EXACOMP_DB_DESCVISIBILITY, "descrid $insql", $params);
        // Personal descriptors can be associated with categories and learning materials through webservices. Remove only the associations.
        $DB->delete_records_select(BLOCK_EXACOMP_DB_DESCCAT, "descrid $insql", $params);
        $DB->delete_records_select(BLOCK_EXACOMP_DB_DESCEXAMP, "descrid $insql", $params);
        // Also remove global grading records created by teacher assessments of personal descriptors in global subjects.
        foreach ([BLOCK_EXACOMP_DB_COMPETENCES, BLOCK_EXACOMP_DB_COMPETENCE_ACTIVITY, BLOCK_EXACOMP_DB_COMPETENCE_USER_MM, BLOCK_EXACOMP_DB_GLOBALGRADINGS] as $table) {
            $DB->delete_records_select($table, "comptype = " . BLOCK_EXACOMP_TYPE_DESCRIPTOR . " AND compid $insql", $params);
        }

        // Remove Diggr+ submission associations without deleting the portfolio items. Filter by competence type to preserve topics and examples with matching IDs.
        $DB->delete_records_select(BLOCK_EXACOMP_DB_ITEM_MM, "competence_type = " . BLOCK_EXACOMP_TYPE_DESCRIPTOR . " AND exacomp_record_id $insql", $params);

        $DB->delete_records_select(BLOCK_EXACOMP_DB_DESCRIPTORS, "id $insql", $params);
    }

    /**
     * Has to be called for every descriptor id which comes from the request and is only read,
     * else student descriptors of other students could be accessed by changing the id.
     * Student descriptors can be read by the owning student, the teachers and the external trainers of this student.
     */
    public static function require_can_access_descriptor($descriptorid): void {
        global $DB, $USER;

        // int cast, because some requests contain lists with non numeric values (eg. "freemat")
        $studentid = $DB->get_field(BLOCK_EXACOMP_DB_DESCRIPTORS, 'studentid', ['id' => (int)$descriptorid]);

        // Personal descriptors are unavailable when the feature is disabled.
        if ($studentid && !get_config('exacomp', 'enable_personal_descriptors')) {
            throw new \block_exacomp_permission_exception('Personal competencies are disabled');
        }

        if (!$studentid || $studentid == $USER->id) {
            return;
        }

        foreach (block_exacomp_get_courseids_by_descriptor($descriptorid) as $courseid) {
            $context = \core\context\course::instance($courseid, IGNORE_MISSING);
            if ($context && block_exacomp_is_teacher($context) && is_enrolled($context, $studentid)) {
                return;
            }
        }

        if ($DB->record_exists(BLOCK_EXACOMP_DB_EXTERNAL_TRAINERS, ['trainerid' => $USER->id, 'studentid' => $studentid])) {
            return;
        }

        throw new \block_exacomp_permission_exception('Student descriptor of another student');
    }

    /**
     * Has to be called for every descriptor id which comes from the request and gets changed or linked to something.
     * Student descriptors can only be modified by the owning student, not by teachers.
     */
    public static function require_can_modify_descriptor($descriptorid): void {
        global $DB, $USER;

        // int cast, because some requests contain lists with non numeric values (eg. "freemat")
        $studentid = $DB->get_field(BLOCK_EXACOMP_DB_DESCRIPTORS, 'studentid', ['id' => (int)$descriptorid]);

        // Personal descriptors cannot be modified when the feature is disabled.
        if ($studentid && !get_config('exacomp', 'enable_personal_descriptors')) {
            throw new \block_exacomp_permission_exception('Personal competencies are disabled');
        }

        if ($studentid && $studentid != $USER->id) {
            throw new \block_exacomp_permission_exception('Student descriptor of another student');
        }
    }

    /**
     * Has to be called for every descriptor id which comes from the request and gets assessed.
     * Student descriptors can only be assessed for the owning student,
     * by this student (self assessment) or by the teachers and external trainers of this student.
     *
     * @param int $studentid the student who gets assessed
     */
    public static function require_can_assess_descriptor($descriptorid, $studentid): void {
        global $DB;

        $ownerid = $DB->get_field(BLOCK_EXACOMP_DB_DESCRIPTORS, 'studentid', ['id' => (int)$descriptorid]);
        if ($ownerid && $ownerid != $studentid) {
            throw new \block_exacomp_permission_exception('Student descriptor of another student');
        }

        static::require_can_access_descriptor($descriptorid);
    }
}
