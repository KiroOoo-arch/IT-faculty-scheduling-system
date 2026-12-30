<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Faculty;
use App\Models\FacultyAvailability;
use App\Models\Room;
use App\Models\Section;
use App\Models\Subject;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * DEMO-ONLY SYNTHETIC PLACEHOLDER SEEDER — BIT + ELEC (24 Sections).
 *
 * WARNING: All `DEM-E*` subjects, `DEMO-*` rooms, and `DEMO ...` faculty rows
 * created by this seeder are SYNTHETIC PLACEHOLDER DATA approved solely for
 * isolated demonstration purposes. They are NOT official institutional
 * Electronics curriculum, faculty, or room records and must NEVER be wired
 * into normal production seeding (`DatabaseSeeder`) or `DepartmentSeeder`.
 *
 * Explicit demo-only activation:
 *   php artisan db:seed --class=BitElecDemoPlaceholderSeeder
 *
 * Scope:
 *   - Exactly 24 demo sections across Years 1-3:
 *       * BIT  (Industrial Technology):  BIT-1A..1D, BIT-2A..2D, BIT-3A..3D (12)
 *       * ELEC (BindTech Electronics):   ELEC-1AE..1DE, ELEC-2AE..2DE, ELEC-3AE..3DE (12)
 *     No BIT-1E / BIT-2E / BIT-3E sections are created.
 *   - Semester layout preserves the verified First / Second / First mapping:
 *       * Year 1 => 1st Semester (8 sections: 4 BIT + 4 ELEC)
 *       * Year 2 => 2nd Semester (8 sections: 4 BIT + 4 ELEC)
 *       * Year 3 => 1st Semester (8 sections: 4 BIT + 4 ELEC)
 *   - Existing BIT curriculum, existing shared minors (`GE101`, `GE102`,
 *     `MATH101`, `ELEC101`, `GE 7`, `GEE 3`, `FL 1`), and cross-department
 *     major `ELEC201` (owned by ELEC, shared to BIT) retain their reviewed
 *     classifications via `DepartmentSeeder`.
 *   - Ten clearly synthetic ELEC major subjects (`DEM-E1-01..02`,
 *     `DEM-E2-01..04`, `DEM-E3-01..04`) are owned exclusively by ELEC with
 *     mandatory owner-only rows in `subject_department_access`.
 *   - Subject-to-section assignment is department-scoped and validated against
 *     `Subject::isSchedulableBySection()` and exact `(year_level, semester_name)`.
 *   - Idempotent and non-destructive: uses `updateOrCreate` / `firstOrCreate` /
 *     `replaceDepartmentAccess` / `syncWithoutDetaching`, and never deletes
 *     existing user or database records.
 */
class BitElecDemoPlaceholderSeeder extends Seeder
{
    public const ACADEMIC_YEAR = '2026-2027';

    /** Preserved verified year => semester mapping (First / Second / First). */
    public const SEMESTER_BY_YEAR = [
        1 => '1st Semester',
        2 => '2nd Semester',
        3 => '1st Semester',
    ];

    public const BIT_SECTION_LETTERS = ['A', 'B', 'C', 'D'];

    public const ELEC_SECTION_LETTERS = ['AE', 'BE', 'CE', 'DE'];

    public const STUDENT_COUNT_BY_YEAR = [
        1 => 40,
        2 => 35,
        3 => 30,
    ];

    /**
     * Explicit BIT curriculum codes per year level.
     * Contains BIT majors, shared minors, and ELEC201 (reviewed SHARED_ACCESS).
     */
    public const BIT_CURRICULUM_BY_YEAR = [
        1 => ['GE101', 'GE102', 'MATH101', 'PROG101', 'ELEC101'],
        2 => ['PROG201', 'DSA201', 'DB201', 'NET201', 'ELEC201'],
        3 => [
            'TPCC 311', 'TPCC 312', 'TPCC 313', 'TPCC 314',
            'TACC 311', 'TACC 312', 'GE 7', 'GEE 3', 'FL 1',
        ],
    ];

    /**
     * Explicit ELEC demo curriculum codes per year level.
     * Contains ONLY ELEC majors (synthetic `DEM-E*` + `ELEC201`) and genuine
     * shared minors. Never includes BIT-owned majors.
     */
    public const ELEC_CURRICULUM_BY_YEAR = [
        1 => ['GE101', 'GE102', 'MATH101', 'ELEC101', 'DEM-E1-01', 'DEM-E1-02'],
        2 => ['ELEC201', 'DEM-E2-01', 'DEM-E2-02', 'DEM-E2-03', 'DEM-E2-04'],
        3 => ['GE 7', 'GEE 3', 'FL 1', 'DEM-E3-01', 'DEM-E3-02', 'DEM-E3-03', 'DEM-E3-04'],
    ];

    /**
     * Synthetic ELEC-only placeholder major subjects.
     * Kept out of `DepartmentSeeder::MAJORS` so official curriculum lists stay pure.
     */
    public const SYNTHETIC_ELEC_SUBJECTS = [
        // Year 1 — 1st Semester (synthetic ELEC majors)
        [
            'code' => 'DEM-E1-01',
            'title' => 'DEMO Basic Electrical Circuits (Placeholder)',
            'year_level' => 1,
            'semester_name' => '1st Semester',
            'lecture_hours' => 2,
            'lab_hours' => 3,
            'lab_room_type' => 'electronics_lab',
        ],
        [
            'code' => 'DEM-E1-02',
            'title' => 'DEMO Technical Drafting & Schematics (Placeholder)',
            'year_level' => 1,
            'semester_name' => '1st Semester',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'lab_room_type' => null,
        ],

        // Year 2 — 2nd Semester (synthetic ELEC majors; complements ELEC201)
        [
            'code' => 'DEM-E2-01',
            'title' => 'DEMO Digital Logic & Circuits (Placeholder)',
            'year_level' => 2,
            'semester_name' => '2nd Semester',
            'lecture_hours' => 2,
            'lab_hours' => 3,
            'lab_room_type' => 'electronics_lab',
        ],
        [
            'code' => 'DEM-E2-02',
            'title' => 'DEMO Analog Electronics & Instrumentation (Placeholder)',
            'year_level' => 2,
            'semester_name' => '2nd Semester',
            'lecture_hours' => 2,
            'lab_hours' => 3,
            'lab_room_type' => 'electronics_lab',
        ],
        [
            'code' => 'DEM-E2-03',
            'title' => 'DEMO Microprocessors & Control Basics (Placeholder)',
            'year_level' => 2,
            'semester_name' => '2nd Semester',
            'lecture_hours' => 2,
            'lab_hours' => 3,
            'lab_room_type' => 'computer_lab',
        ],
        [
            'code' => 'DEM-E2-04',
            'title' => 'DEMO Electronics Safety & Workshop Standards (Placeholder)',
            'year_level' => 2,
            'semester_name' => '2nd Semester',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'lab_room_type' => null,
        ],

        // Year 3 — 1st Semester (synthetic ELEC majors)
        [
            'code' => 'DEM-E3-01',
            'title' => 'DEMO Embedded Systems & Interfacing (Placeholder)',
            'year_level' => 3,
            'semester_name' => '1st Semester',
            'lecture_hours' => 2,
            'lab_hours' => 3,
            'lab_room_type' => 'electronics_lab',
        ],
        [
            'code' => 'DEM-E3-02',
            'title' => 'DEMO Industrial Power Electronics (Placeholder)',
            'year_level' => 3,
            'semester_name' => '1st Semester',
            'lecture_hours' => 2,
            'lab_hours' => 3,
            'lab_room_type' => 'electronics_lab',
        ],
        [
            'code' => 'DEM-E3-03',
            'title' => 'DEMO Communications & Signal Systems (Placeholder)',
            'year_level' => 3,
            'semester_name' => '1st Semester',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'lab_room_type' => null,
        ],
        [
            'code' => 'DEM-E3-04',
            'title' => 'DEMO Electronics Capstone & Diagnostics (Placeholder)',
            'year_level' => 3,
            'semester_name' => '1st Semester',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'lab_room_type' => null,
        ],
    ];

    /** Baseline demo rooms (mirrors DemoDataSeeder; never counts DatabaseSeeder rooms). */
    public const BASELINE_DEMO_ROOMS = [
        ['name' => 'R201', 'type' => 'lecture', 'capacity' => 40, 'status' => 'available'],
        ['name' => 'R202', 'type' => 'lecture', 'capacity' => 40, 'status' => 'available'],
        ['name' => 'R203', 'type' => 'lecture', 'capacity' => 45, 'status' => 'available'],
        ['name' => 'LAB2', 'type' => 'computer_lab', 'capacity' => 40, 'status' => 'available'],
        ['name' => 'LAB3', 'type' => 'computer_lab', 'capacity' => 45, 'status' => 'available'],
        ['name' => 'ELC1', 'type' => 'electronics_lab', 'capacity' => 40, 'status' => 'available'],
    ];

    /**
     * Clearly labelled synthetic demo rooms sized to the 24-section curriculum:
     *   - 1st Sem lecture demand = 292h (76x3h + 32x2h) across 7 rooms = 385h (75.8% util)
     *   - 1st Sem elec_lab = 60h (20x3h), 2nd Sem = 48h (16x3h) across 3 rooms = 45x3h blocks
     *   - 2nd Sem comp_lab = 60h (20x3h) across 3 rooms = 45x3h blocks
     * All rooms seat >= 40 students (eligible for Years 1-3: 40, 35, 30 students).
     */
    public const SYNTHETIC_DEMO_ROOMS = [
        ['name' => 'DEMO-R301', 'type' => 'lecture', 'capacity' => 40, 'status' => 'available'],
        ['name' => 'DEMO-R302', 'type' => 'lecture', 'capacity' => 40, 'status' => 'available'],
        ['name' => 'DEMO-R303', 'type' => 'lecture', 'capacity' => 45, 'status' => 'available'],
        ['name' => 'DEMO-R304', 'type' => 'lecture', 'capacity' => 45, 'status' => 'available'],
        ['name' => 'DEMO-ELC2', 'type' => 'electronics_lab', 'capacity' => 40, 'status' => 'available'],
        ['name' => 'DEMO-ELC3', 'type' => 'electronics_lab', 'capacity' => 45, 'status' => 'available'],
        ['name' => 'DEMO-LAB4', 'type' => 'computer_lab', 'capacity' => 40, 'status' => 'available'],
    ];

    /**
     * Clearly labelled synthetic demo faculty (all max_teaching_load = 24h,
     * Mon-Fri 07:00-19:00) covering shared-minor overflow and all synthetic
     * ELEC majors without modifying official/baseline faculty records or
     * relaxing teaching-load caps.
     */
    public const SYNTHETIC_FACULTY_ROSTER = [
        ['name' => 'DEMO Instr. Clara Bautista (Shared Minors)', 'subjects' => ['GE101', 'GEE 3']],
        ['name' => 'DEMO Instr. Marco Villanueva (Shared Minors)', 'subjects' => ['GE102', 'GE 7']],
        ['name' => 'DEMO Instr. Teresa Dizon (Shared Minors)', 'subjects' => ['MATH101', 'FL 1']],
        ['name' => 'DEMO Engr. Rafael Mendoza (ELEC)', 'subjects' => ['ELEC101', 'DEM-E1-01', 'ELEC201', 'DEM-E2-01']],
        ['name' => 'DEMO Engr. Lorna Castillo (ELEC)', 'subjects' => ['ELEC101', 'DEM-E1-01', 'DEM-E2-01', 'DEM-E2-04']],
        ['name' => 'DEMO Engr. Victor Soriano (ELEC)', 'subjects' => ['DEM-E1-02', 'DEM-E3-03', 'DEM-E2-02', 'DEM-E2-04']],
        ['name' => 'DEMO Engr. Hannah Morales (ELEC)', 'subjects' => ['DEM-E3-01', 'DEM-E3-03', 'DEM-E2-02']],
        ['name' => 'DEMO Engr. Dante Navarro (ELEC)', 'subjects' => ['DEM-E3-01', 'DEM-E3-02', 'DEM-E2-03']],
        ['name' => 'DEMO Engr. Sofia Pascual (ELEC)', 'subjects' => ['DEM-E3-02', 'DEM-E3-04', 'DEM-E2-03', 'ELEC201']],
    ];

    public function run(): void
    {
        $this->seedRooms();
        $subjects = $this->seedReviewedBitAndSharedSubjects();

        // Ensure canonical departments (`BIT`, `ELEC`) exist and apply reviewed
        // classifications/access to the existing BIT & shared catalogue before
        // adding synthetic ELEC-only subjects and claiming sections.
        $this->call(DepartmentSeeder::class);

        $bitDepartmentId = self::resolveDepartmentIdByCode('BIT');
        $elecDepartmentId = self::resolveDepartmentIdByCode('ELEC');

        $subjects = $subjects + $this->seedSyntheticElecSubjects($elecDepartmentId);

        // Reload subjects so classification, department_id and departmentAccess
        // reflect the post-DepartmentSeeder database state.
        $freshSubjects = Subject::with(['department', 'departmentAccess'])
            ->whereIn('code', array_keys($subjects))
            ->get()
            ->keyBy('code')
            ->all();

        $sections = $this->seedSections($bitDepartmentId, $elecDepartmentId);
        $this->attachSubjectsToSections($sections, $freshSubjects);
        $this->seedFaculty();
    }

    /**
     * Resolve a department primary key from its stable `code`, never assuming
     * numeric insertion-order IDs (such as 1 or 2).
     */
    public static function resolveDepartmentIdByCode(string $code): int
    {
        $id = Department::where('code', $code)->value('id');

        if ($id === null) {
            throw new RuntimeException(
                "Required department '{$code}' is missing. Run DepartmentSeeder before BitElecDemoPlaceholderSeeder."
            );
        }

        return (int) $id;
    }

    private function seedRooms(): void
    {
        foreach (array_merge(self::BASELINE_DEMO_ROOMS, self::SYNTHETIC_DEMO_ROOMS) as $room) {
            Room::updateOrCreate(['name' => $room['name']], $room);
        }
    }

    /**
     * Existing reviewed BIT + shared subjects (identical definitions to
     * DemoDataSeeder::seedSubjects(), classified by DepartmentSeeder).
     *
     * @return array<string, Subject>
     */
    private function seedReviewedBitAndSharedSubjects(): array
    {
        $catalogue = [
            // Year 1, 1st Semester
            ['code' => 'GE101', 'title' => 'Understanding the Self', 'year_level' => 1, 'semester_name' => '1st Semester', 'lecture_hours' => 3, 'lab_hours' => 0, 'lab_room_type' => null],
            ['code' => 'GE102', 'title' => 'Readings in Philippine History', 'year_level' => 1, 'semester_name' => '1st Semester', 'lecture_hours' => 3, 'lab_hours' => 0, 'lab_room_type' => null],
            ['code' => 'MATH101', 'title' => 'Mathematics in the Modern World', 'year_level' => 1, 'semester_name' => '1st Semester', 'lecture_hours' => 3, 'lab_hours' => 0, 'lab_room_type' => null],
            ['code' => 'PROG101', 'title' => 'Computer Programming 1', 'year_level' => 1, 'semester_name' => '1st Semester', 'lecture_hours' => 2, 'lab_hours' => 3, 'lab_room_type' => 'computer_lab'],
            ['code' => 'ELEC101', 'title' => 'Fundamentals of Electronics', 'year_level' => 1, 'semester_name' => '1st Semester', 'lecture_hours' => 2, 'lab_hours' => 3, 'lab_room_type' => 'electronics_lab'],

            // Year 2, 2nd Semester
            ['code' => 'PROG201', 'title' => 'Object-Oriented Programming', 'year_level' => 2, 'semester_name' => '2nd Semester', 'lecture_hours' => 2, 'lab_hours' => 3, 'lab_room_type' => 'computer_lab'],
            ['code' => 'DSA201', 'title' => 'Data Structures and Algorithms', 'year_level' => 2, 'semester_name' => '2nd Semester', 'lecture_hours' => 2, 'lab_hours' => 3, 'lab_room_type' => 'computer_lab'],
            ['code' => 'DB201', 'title' => 'Information Management', 'year_level' => 2, 'semester_name' => '2nd Semester', 'lecture_hours' => 2, 'lab_hours' => 3, 'lab_room_type' => 'computer_lab'],
            ['code' => 'NET201', 'title' => 'Computer Networking 1', 'year_level' => 2, 'semester_name' => '2nd Semester', 'lecture_hours' => 2, 'lab_hours' => 3, 'lab_room_type' => 'computer_lab'],
            ['code' => 'ELEC201', 'title' => 'Electronic Devices and Circuits', 'year_level' => 2, 'semester_name' => '2nd Semester', 'lecture_hours' => 2, 'lab_hours' => 3, 'lab_room_type' => 'electronics_lab'],

            // Year 3, 1st Semester
            ['code' => 'TPCC 311', 'title' => 'Mobile Programming', 'year_level' => 3, 'semester_name' => '1st Semester', 'lecture_hours' => 2, 'lab_hours' => 3, 'lab_room_type' => 'computer_lab'],
            ['code' => 'TPCC 312', 'title' => 'System Analysis and Design', 'year_level' => 3, 'semester_name' => '1st Semester', 'lecture_hours' => 3, 'lab_hours' => 0, 'lab_room_type' => null],
            ['code' => 'TPCC 313', 'title' => 'Project Study 1 with Intellectual Property Rights', 'year_level' => 3, 'semester_name' => '1st Semester', 'lecture_hours' => 3, 'lab_hours' => 0, 'lab_room_type' => null],
            ['code' => 'TPCC 314', 'title' => 'Information Assurance and Security', 'year_level' => 3, 'semester_name' => '1st Semester', 'lecture_hours' => 2, 'lab_hours' => 3, 'lab_room_type' => 'computer_lab'],
            ['code' => 'TACC 311', 'title' => 'Industrial Organization and Management', 'year_level' => 3, 'semester_name' => '1st Semester', 'lecture_hours' => 3, 'lab_hours' => 0, 'lab_room_type' => null],
            ['code' => 'TACC 312', 'title' => 'Industrial Psychology', 'year_level' => 3, 'semester_name' => '1st Semester', 'lecture_hours' => 3, 'lab_hours' => 0, 'lab_room_type' => null],
            ['code' => 'GE 7', 'title' => 'The Contemporary World', 'year_level' => 3, 'semester_name' => '1st Semester', 'lecture_hours' => 3, 'lab_hours' => 0, 'lab_room_type' => null],
            ['code' => 'GEE 3', 'title' => 'Environmental Science', 'year_level' => 3, 'semester_name' => '1st Semester', 'lecture_hours' => 3, 'lab_hours' => 0, 'lab_room_type' => null],
            ['code' => 'FL 1', 'title' => 'Foreign Language 1', 'year_level' => 3, 'semester_name' => '1st Semester', 'lecture_hours' => 3, 'lab_hours' => 0, 'lab_room_type' => null],
        ];

        $subjects = [];
        foreach ($catalogue as $subject) {
            $subjects[$subject['code']] = Subject::updateOrCreate(
                ['code' => $subject['code']],
                $subject + ['is_active' => true]
            );
        }

        return $subjects;
    }

    /**
     * Seed synthetic ELEC-only placeholder majors with explicit ownership and
     * mandatory owner-only access grant rows in `subject_department_access`.
     *
     * @return array<string, Subject>
     */
    private function seedSyntheticElecSubjects(int $elecDepartmentId): array
    {
        $subjects = [];

        foreach (self::SYNTHETIC_ELEC_SUBJECTS as $entry) {
            $subject = Subject::updateOrCreate(
                ['code' => $entry['code']],
                $entry + [
                    'is_active' => true,
                    'classification' => Subject::CLASSIFICATION_MAJOR,
                    'department_id' => $elecDepartmentId,
                ]
            );

            // Mandatory owner access grant (ELEC only; never shared with BIT).
            $subject->replaceDepartmentAccess([$elecDepartmentId]);
            $subjects[$entry['code']] = $subject;
        }

        return $subjects;
    }

    /**
     * Seed the exact 24 intended sections:
     *   - BIT-1A..1D, BIT-2A..2D, BIT-3A..3D (12)
     *   - ELEC-1AE..1DE, ELEC-2AE..2DE, ELEC-3AE..3DE (12)
     *
     * @return array<string, array{section: Section, department_code: string}>
     */
    private function seedSections(int $bitDepartmentId, int $elecDepartmentId): array
    {
        $plans = [
            ['code' => 'BIT', 'department_id' => $bitDepartmentId, 'letters' => self::BIT_SECTION_LETTERS],
            ['code' => 'ELEC', 'department_id' => $elecDepartmentId, 'letters' => self::ELEC_SECTION_LETTERS],
        ];

        $sections = [];

        foreach ($plans as $plan) {
            foreach (self::SEMESTER_BY_YEAR as $year => $semester) {
                foreach ($plan['letters'] as $letter) {
                    $name = "{$plan['code']}-{$year}{$letter}";
                    $section = Section::updateOrCreate(
                        ['name' => $name],
                        [
                            'year_level' => $year,
                            'academic_year' => self::ACADEMIC_YEAR,
                            'semester_name' => $semester,
                            'preferred_days' => [1, 2, 3, 4, 5],
                            'preferred_start_time' => '07:00',
                            'preferred_end_time' => '19:00',
                            'student_count' => self::STUDENT_COUNT_BY_YEAR[$year],
                            'department_id' => $plan['department_id'],
                        ]
                    );

                    $section->load('department');

                    $sections[$name] = [
                        'section' => $section,
                        'department_code' => $plan['code'],
                    ];
                }
            }
        }

        return $sections;
    }

    /**
     * Department-aware, fail-closed subject-to-section attachment.
     * Refuses any subject whose year, semester, or department authorization
     * does not match the section before writing `section_subjects`.
     *
     * @param  array<string, array{section: Section, department_code: string}>  $sections
     * @param  array<string, Subject>  $subjects
     */
    private function attachSubjectsToSections(array $sections, array $subjects): void
    {
        foreach ($sections as $entry) {
            /** @var Section $section */
            $section = $entry['section'];
            $deptCode = $entry['department_code'];
            $year = (int) $section->year_level;

            $curriculum = $deptCode === 'BIT'
                ? (self::BIT_CURRICULUM_BY_YEAR[$year] ?? [])
                : (self::ELEC_CURRICULUM_BY_YEAR[$year] ?? []);

            $subjectIds = [];

            foreach ($curriculum as $code) {
                if (! isset($subjects[$code])) {
                    throw new RuntimeException("Demo curriculum subject '{$code}' was not seeded.");
                }

                $subject = $subjects[$code];

                if ((int) $subject->year_level !== $year
                    || $subject->semester_name !== $section->semester_name) {
                    throw new RuntimeException(
                        "Subject '{$code}' (Year {$subject->year_level}, {$subject->semester_name}) "
                        ."does not match section '{$section->name}' (Year {$year}, {$section->semester_name})."
                    );
                }

                $conflict = $subject->assignmentConflictReason($section);
                if ($conflict !== null) {
                    throw new RuntimeException(
                        "Cannot assign '{$code}' to '{$section->name}': {$conflict}"
                    );
                }

                $subjectIds[] = $subject->id;
            }

            // Idempotent under section_subjects(section_id, subject_id) unique index.
            $section->subjects()->syncWithoutDetaching(array_values(array_unique($subjectIds)));
        }
    }

    /**
     * Seed baseline demo faculty (preserving existing records unchanged) plus
     * clearly labelled synthetic `DEMO ...` faculty with explicit qualifications
     * and Mon-Fri 07:00-19:00 availability.
     */
    private function seedFaculty(): void
    {
        $baselineRoster = [
            ['name' => 'Engr. Alvin Bacalso', 'subjects' => ['ELEC101', 'ELEC201']],
            ['name' => 'Dr. Marilou Sanchez', 'subjects' => ['GE101', 'GEE 3']],
            ['name' => 'Prof. Noel Abella', 'subjects' => ['GE102', 'GE 7']],
            ['name' => 'Ms. Kristine Dela Cruz', 'subjects' => ['MATH101', 'TPCC 312']],
            ['name' => 'Mr. Jayson Velasco', 'subjects' => ['PROG101', 'PROG201', 'PROG3']],
            ['name' => 'Ms. Andrea Lim', 'subjects' => ['DSA201', 'TPCC 311']],
            ['name' => 'Mr. Ronald Espina', 'subjects' => ['DB201', 'TPCC 314']],
            ['name' => 'Ms. Shiela Marie Ocampo', 'subjects' => ['NET201', 'TPCC 312']],
            ['name' => 'Prof. Eduardo Narciso', 'subjects' => ['TPCC 313', 'FL 1']],
            ['name' => 'Mrs. Grace Villanueva', 'subjects' => ['TACC 311', 'TACC 312']],
            ['name' => 'Mr. Dennis Cabahug', 'subjects' => ['FL 1', 'GE 7']],
            ['name' => 'Ms. Aileen Torregosa', 'subjects' => ['TPCC 311', 'DSA201']],
            ['name' => 'Mr. Philip Andaya', 'subjects' => ['ELEC201', 'PROG101']],
            ['name' => 'Ms. Ruby Salazar', 'subjects' => ['TACC 312', 'GEE 3']],
        ];

        $roster = array_merge($baselineRoster, self::SYNTHETIC_FACULTY_ROSTER);

        foreach ($roster as $entry) {
            $faculty = Faculty::firstOrCreate(
                ['name' => $entry['name']],
                ['faculty_type' => 'full_time', 'max_teaching_load' => 24, 'is_active' => true]
            );

            $subjectIds = Subject::whereIn('code', $entry['subjects'])->pluck('id')->all();
            $faculty->subjects()->syncWithoutDetaching($subjectIds);

            foreach ([1, 2, 3, 4, 5] as $day) {
                FacultyAvailability::updateOrCreate(
                    ['faculty_id' => $faculty->id, 'day_of_week' => $day],
                    ['start_time' => '07:00', 'end_time' => '19:00']
                );
            }
        }
    }
}
