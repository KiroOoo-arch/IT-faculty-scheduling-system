import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import {
  buildPrintableTermSections,
  getDayLabel,
  mergedMinutesForTermSessions,
} from '../src/utils/facultySchedulePrint.ts'

const __dirname = dirname(fileURLToPath(import.meta.url))
const frontendRoot = resolve(__dirname, '..')

// Mirrors Faculty ID 1's 13 published sessions across 1st and 2nd Semesters
// 2026-2027, intentionally scrambled with 2nd Semester first to verify
// deterministic ordering and term-heading isolation.
const FACULTY_1_SESSIONS = [
  { id: 199, day_of_week: 1, start_time: '07:00', end_time: '09:00', session_type: 'lecture', subject_code: 'ELEC201', subject_title: 'Electronics 2', room: 'R202', section: 'ELEC-2CE', section_year_level: 2, semester_name: '2nd Semester', academic_year: '2026-2027', hours: 2 },
  { id: 170, day_of_week: 1, start_time: '09:00', end_time: '12:00', session_type: 'laboratory', subject_code: 'ELEC201', subject_title: 'Electronics 2', room: 'DEMO-ELC3', section: 'BIT-2C', section_year_level: 2, semester_name: '2nd Semester', academic_year: '2026-2027', hours: 3 },
  { id: 182, day_of_week: 3, start_time: '09:00', end_time: '12:00', session_type: 'laboratory', subject_code: 'ELEC201', subject_title: 'Electronics 2', room: 'ELC1', section: 'ELEC-2AE', section_year_level: 2, semester_name: '2nd Semester', academic_year: '2026-2027', hours: 3 },
  { id: 181, day_of_week: 4, start_time: '10:00', end_time: '12:00', session_type: 'lecture', subject_code: 'ELEC201', subject_title: 'Electronics 2', room: 'DEMO-R304', section: 'ELEC-2AE', section_year_level: 2, semester_name: '2nd Semester', academic_year: '2026-2027', hours: 2 },
  { id: 209, day_of_week: 4, start_time: '13:00', end_time: '16:00', session_type: 'laboratory', subject_code: 'ELEC201', subject_title: 'Electronics 2', room: 'ELC1', section: 'ELEC-2DE', section_year_level: 2, semester_name: '2nd Semester', academic_year: '2026-2027', hours: 3 },
  { id: 139, day_of_week: 1, start_time: '07:00', end_time: '09:00', session_type: 'lecture', subject_code: 'ELEC101', subject_title: 'Electronics 1', room: 'DEMO-R301', section: 'BIT-1D', section_year_level: 1, semester_name: '1st Semester', academic_year: '2026-2027', hours: 2 },
  { id: 132, day_of_week: 1, start_time: '10:00', end_time: '12:00', session_type: 'lecture', subject_code: 'ELEC101', subject_title: 'Electronics 1', room: 'R201', section: 'BIT-1C', section_year_level: 1, semester_name: '1st Semester', academic_year: '2026-2027', hours: 2 },
  { id: 100, day_of_week: 1, start_time: '14:00', end_time: '16:00', session_type: 'lecture', subject_code: 'ELEC101', subject_title: 'Electronics 1', room: 'DEMO-R304', section: 'ELEC-1CE', section_year_level: 1, semester_name: '1st Semester', academic_year: '2026-2027', hours: 2 },
  { id: 109, day_of_week: 1, start_time: '16:00', end_time: '19:00', session_type: 'laboratory', subject_code: 'ELEC101', subject_title: 'Electronics 1', room: 'ELC1', section: 'ELEC-1DE', section_year_level: 1, semester_name: '1st Semester', academic_year: '2026-2027', hours: 3 },
  { id: 125, day_of_week: 2, start_time: '10:00', end_time: '12:00', session_type: 'lecture', subject_code: 'ELEC101', subject_title: 'Electronics 1', room: 'DEMO-R304', section: 'BIT-1B', section_year_level: 1, semester_name: '1st Semester', academic_year: '2026-2027', hours: 2 },
  { id: 140, day_of_week: 3, start_time: '07:00', end_time: '10:00', session_type: 'laboratory', subject_code: 'ELEC101', subject_title: 'Electronics 1', room: 'DEMO-ELC3', section: 'BIT-1D', section_year_level: 1, semester_name: '1st Semester', academic_year: '2026-2027', hours: 3 },
  { id: 93, day_of_week: 4, start_time: '09:00', end_time: '12:00', session_type: 'laboratory', subject_code: 'ELEC101', subject_title: 'Electronics 1', room: 'ELC1', section: 'ELEC-1BE', section_year_level: 1, semester_name: '1st Semester', academic_year: '2026-2027', hours: 3 },
  { id: 118, day_of_week: 5, start_time: '10:00', end_time: '12:00', session_type: 'lecture', subject_code: 'ELEC101', subject_title: 'Electronics 1', room: 'R203', section: 'BIT-1A', section_year_level: 1, semester_name: '1st Semester', academic_year: '2026-2027', hours: 2 },
]

test('1. Printable term sections isolate semesters, preserve order, and reconcile 19h / 13h per term', () => {
  const sections = buildPrintableTermSections(FACULTY_1_SESSIONS, 24)

  assert.equal(sections.length, 2)

  // Deterministic order: 1st Semester first, 2nd Semester second
  assert.equal(sections[0].academic_year, '2026-2027')
  assert.equal(sections[0].semester_name, '1st Semester')
  assert.equal(sections[0].heading, '1st Semester · A.Y. 2026-2027')
  assert.equal(sections[0].assigned_hours, 19)
  assert.equal(sections[0].utilization_percent, 79.2)
  assert.equal(sections[0].sessions.length, 8)
  assert.ok(sections[0].sessions.every((s) => s.semester_name === '1st Semester' && s.academic_year === '2026-2027'))

  assert.equal(sections[1].academic_year, '2026-2027')
  assert.equal(sections[1].semester_name, '2nd Semester')
  assert.equal(sections[1].heading, '2nd Semester · A.Y. 2026-2027')
  assert.equal(sections[1].assigned_hours, 13)
  assert.equal(sections[1].utilization_percent, 54.2)
  assert.equal(sections[1].sessions.length, 5)
  assert.ok(sections[1].sessions.every((s) => s.semester_name === '2nd Semester' && s.academic_year === '2026-2027'))
})

test('2. Weekly grid and Weekly Load Summary derive from the exact same term session list and agree on every field', () => {
  const sections = buildPrintableTermSections(FACULTY_1_SESSIONS, 24)

  for (const term of sections) {
    const gridSessions = []
    for (const d of term.days) {
      for (const slot of term.slots) {
        const cell = term.grid.get(`${d}-${slot}`) ?? []
        for (const s of cell) {
          assert.equal(s.day_of_week, d, 'Grid column day must match session day_of_week')
          gridSessions.push(s)
        }
      }
    }

    assert.equal(gridSessions.length, term.sessions.length)

    const summaryById = new Map(term.sessions.map((s) => [s.id, s]))
    for (const gs of gridSessions) {
      const ss = summaryById.get(gs.id)
      assert.ok(ss, `Grid session ${gs.id} must exist in Weekly Load Summary`)
      assert.equal(getDayLabel(gs.day_of_week), getDayLabel(ss.day_of_week))
      assert.equal(gs.subject_code, ss.subject_code)
      assert.equal(gs.section, ss.section)
      assert.equal(gs.room, ss.room)
      assert.equal(gs.start_time, ss.start_time)
      assert.equal(gs.end_time, ss.end_time)
      assert.equal(gs.hours, ss.hours)
    }
  }
})

test('3. Per-term interval merging merges within-term overlaps/adjacency and keeps cross-term overlaps separate', () => {
  const sessions = [
    // 1st Sem Monday: 09:00-11:00 + 10:00-12:00 (overlap) + 12:00-14:00 (adjacent) = 5h merged
    { id: 1, day_of_week: 1, start_time: '09:00', end_time: '11:00', session_type: 'lecture', subject_code: 'IT101', subject_title: 'Intro', room: 'R1', section: 'BIT-1A', section_year_level: 1, semester_name: '1st Semester', academic_year: '2026-2027', hours: 2 },
    { id: 2, day_of_week: 1, start_time: '10:00', end_time: '12:00', session_type: 'lecture', subject_code: 'IT102', subject_title: 'Prog', room: 'R2', section: 'BIT-1B', section_year_level: 1, semester_name: '1st Semester', academic_year: '2026-2027', hours: 2 },
    { id: 3, day_of_week: 1, start_time: '12:00', end_time: '14:00', session_type: 'lecture', subject_code: 'IT103', subject_title: 'Web', room: 'R3', section: 'BIT-1C', section_year_level: 1, semester_name: '1st Semester', academic_year: '2026-2027', hours: 2 },
    // 2nd Sem Monday: 09:00-12:00 (same weekday & time as 1st Sem!) = 3h in its own term
    { id: 4, day_of_week: 1, start_time: '09:00', end_time: '12:00', session_type: 'laboratory', subject_code: 'IT201', subject_title: 'Lab', room: 'L1', section: 'BIT-2A', section_year_level: 2, semester_name: '2nd Semester', academic_year: '2026-2027', hours: 3 },
  ]

  const sections = buildPrintableTermSections(sessions, 24)
  assert.equal(sections.length, 2)
  assert.equal(sections[0].assigned_hours, 5)
  assert.equal(sections[0].utilization_percent, 20.8)
  assert.equal(sections[1].assigned_hours, 3)
  assert.equal(sections[1].utilization_percent, 12.5)
  assert.equal(mergedMinutesForTermSessions(sections[0].sessions), 300)
  assert.equal(mergedMinutesForTermSessions(sections[1].sessions), 180)
})

test('4. ReportsPage and PrintableFacultySchedule preserve required per-term UI and print controls', () => {
  const reportsPage = readFileSync(resolve(frontendRoot, 'src/pages/admin/ReportsPage.tsx'), 'utf8')
  assert.match(reportsPage, /Academic Year/)
  assert.match(reportsPage, /Semester/)
  assert.match(reportsPage, /academic_year/)
  assert.match(reportsPage, /semester_name/)
  assert.match(reportsPage, /key=\{rowKey\}/)
  assert.match(reportsPage, /new Set\(facultyWorkload\.map\(\(f\) => f\.faculty_id\)\)\.size/)

  const printablePage = readFileSync(resolve(frontendRoot, 'src/pages/PrintableFacultySchedule.tsx'), 'utf8')
  assert.match(printablePage, /PrintLetterhead/)
  assert.match(printablePage, /window\.print\(\)/)
  assert.match(printablePage, /@media print/)
  assert.match(printablePage, /@page\s*\{\s*size:\s*A4 landscape;\s*margin:\s*12mm;\s*\}/)
  assert.match(printablePage, /\.no-print\s*\{\s*display:\s*none\s*!important;\s*\}/)
  assert.match(printablePage, /\.term-section \+ \.term-section/)
  assert.match(printablePage, /buildPrintableTermSections/)
  assert.doesNotMatch(printablePage, /data\.total_hours.*max_teaching_load/)
})
