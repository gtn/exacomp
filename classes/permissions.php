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
}
