<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace block_exacomp;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/enrollib.php');

class permissions {
    public static function get_course_students(int $courseid): array {
        // Get all enrolled users in the course
        $context = \context_course::instance($courseid);
        $users = get_enrolled_users($context, 'block/exacomp:student', orderby: 'u.lastname, u.firstname');

        // filter all users, which are also a teacher in the course
        // then they are a teacher and not a student
        $users = array_filter($users, fn($user) => !has_capability('block/exacomp:teacher', $context, $user->id));

        return $users;
    }

    public static function get_course_teachers(int $courseid): array {
        $context = \context_course::instance($courseid);
        return get_enrolled_users($context, 'block/exacomp:teacher', orderby: 'u.lastname, u.firstname');
    }

    /**
     * Determines the student ownership scope for personal descriptors.
     *
     * Students can access their own personal descriptors.
     * Teachers can access personal descriptors of a selected course student if the current view allows it.
     *
     * The caller must ensure that the current user can access the course.
     *
     * @param int $courseid ID of the course.
     * @param int|null $selectedstudentid ID of the selected student.
     * @param bool $allowteacherview Whether teacher access is allowed in this view.
     * @param array|null $coursestudents Previously retrieved course students, or null to retrieve them here.
     * @return int|null Authorized student ID or null for regular descriptors only.
     */
    public static function get_descriptor_ownership_scope(int $courseid, ?int $selectedstudentid = null, bool $allowteacherview = false, ?array $coursestudents = null): ?int {
        global $USER;

        // Only enable ownership scopes if personal descriptors are enabled.
        if (!BLOCK_EXACOMP_ENABLE_PERSONAL_DESCRIPTORS) {
            return null;
        }

        $context = \context_course::instance($courseid);

        if (has_capability('block/exacomp:teacher', $context)) {
            if (!$allowteacherview || $selectedstudentid === null || $selectedstudentid <= 0) {
                return null;
            }
        } else {
            $selectedstudentid = (int)$USER->id;
        }

        $coursestudents = $coursestudents ?? self::get_course_students($courseid);

        return isset($coursestudents[$selectedstudentid]) ? $selectedstudentid : null;
    }

    /**
     * Checks whether a personal descriptor may be assessed by the current user.
     *
     * Regular descriptors remain subject to the existing assessment permissions.
     *
     * The caller must enforce the existing course access and assessment permissions.
     *
     * @param int $courseid ID of the course.
     * @param int $studentid ID of the student being assessed.
     * @param int $comptype Type of competency.
     * @param int $compid ID of the competency.
     * @param int $role Assessment role.
     * @return void
     * @throws \block_exacomp_permission_exception
     */
    public static function require_descriptor_assessment_permission(int $courseid, int $studentid, int $comptype, int $compid, int $role): void {
        global $DB, $USER;

        // Ownership restrictions only apply to descriptors.
        if (!in_array($comptype, [BLOCK_EXACOMP_TYPE_DESCRIPTOR, BLOCK_EXACOMP_TYPE_DESCRIPTOR_PARENT, BLOCK_EXACOMP_TYPE_DESCRIPTOR_CHILD], true)) {
            return;
        }

        $descriptor = $DB->get_record(BLOCK_EXACOMP_DB_DESCRIPTORS, ['id' => $compid], 'id, studentid', MUST_EXIST);

        // Preserve existing assessment behaviour for regular descriptors.
        if ($descriptor->studentid === null) {
            return;
        }

        // Personal descriptors can only be assessed when the feature is enabled.
        if (!BLOCK_EXACOMP_ENABLE_PERSONAL_DESCRIPTORS) {
            throw new \block_exacomp_permission_exception('Personal competencies are disabled');
        }
        $context = \context_course::instance($courseid);

        // A personal descriptor may only be assessed for its owner.
        if ((int)$descriptor->studentid !== $studentid) {
            throw new \block_exacomp_permission_exception('Not allowed to assess this personal descriptor');
        }

        // Students may self-assess their own descriptors.
        // Teachers may assess personal descriptors of their course students.
        if ($role == BLOCK_EXACOMP_ROLE_STUDENT) {
            $allowed = $studentid === (int)$USER->id && block_exacomp_is_student($context);
        } else if ($role == BLOCK_EXACOMP_ROLE_TEACHER) {
            $allowed = block_exacomp_is_teacher($context);
        } else {
            $allowed = false;
        }

        if (!$allowed) {
            throw new \block_exacomp_permission_exception('Not allowed to assess this personal descriptor');
        }

        // Verify that the owner is a student in the associated course.
        if (!is_enrolled($context, $studentid, 'block/exacomp:student') || block_exacomp_is_teacher($context, $studentid) || !in_array($courseid, block_exacomp_get_courseids_by_descriptor($compid))) {
            throw new \block_exacomp_permission_exception('Not allowed to assess this personal descriptor in this course');
        }
    }
}
