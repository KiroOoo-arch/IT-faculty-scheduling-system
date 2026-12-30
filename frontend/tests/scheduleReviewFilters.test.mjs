import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import {
  filterReviewSchedules,
  getDepartmentOptions,
  getSectionFilterOptions,
  getYearLevelOptions,
  sanitizeSelectedSectionId,
} from '../src/utils/scheduleReviewFilters.ts'

const __dirname = dirname(fileURLToPath(import.meta.url))
const frontendRoot = resolve(__dirname, '..')

const BIT_DEPT = { id: 1, code: 'BIT', name: 'Industrial Technology' }
const ELEC_DEPT = { id: 2, code: 'ELEC', name: 'BindTech Electronics' }

const SEMESTER_BY_YEAR = {
  1: '1st Semester',
  2: '2nd Semester',
  3: '1st Semester',
}

// Deliberately scrambled order to verify deterministic sorting does not rely on API order.
function buildTrackASections() {
  const specs = [
    { id: 24, name: 'ELEC-3DE', year_level: 3, dept: ELEC_DEPT },
    { id: 12, name: 'BIT-3D', year_level: 3, dept: BIT_DEPT },
    { id: 18, name: 'ELEC-2BE', year_level: 2, dept: ELEC_DEPT },
    { id: 1, name: 'BIT-1A', year_level: 1, dept: BIT_DEPT },
    { id: 13, name: 'ELEC-1AE', year_level: 1, dept: ELEC_DEPT },
    { id: 6, name: 'BIT-2B', year_level: 2, dept: BIT_DEPT },
    { id: 20, name: 'ELEC-2DE', year_level: 2, dept: ELEC_DEPT },
    { id: 9, name: 'BIT-3A', year_level: 3, dept: BIT_DEPT },
    { id: 2, name: 'BIT-1B', year_level: 1, dept: BIT_DEPT },
    { id: 14, name: 'ELEC-1BE', year_level: 1, dept: ELEC_DEPT },
    { id: 5, name: 'BIT-2A', year_level: 2, dept: BIT_DEPT },
    { id: 21, name: 'ELEC-3AE', year_level: 3, dept: ELEC_DEPT },
    { id: 3, name: 'BIT-1C', year_level: 1, dept: BIT_DEPT },
    { id: 7, name: 'BIT-2C', year_level: 2, dept: BIT_DEPT },
    { id: 11, name: 'BIT-3C', year_level: 3, dept: BIT_DEPT },
    { id: 15, name: 'ELEC-1CE', year_level: 1, dept: ELEC_DEPT },
    { id: 19, name: 'ELEC-2CE', year_level: 2, dept: ELEC_DEPT },
    { id: 23, name: 'ELEC-3CE', year_level: 3, dept: ELEC_DEPT },
    { id: 4, name: 'BIT-1D', year_level: 1, dept: BIT_DEPT },
    { id: 8, name: 'BIT-2D', year_level: 2, dept: BIT_DEPT },
    { id: 10, name: 'BIT-3B', year_level: 3, dept: BIT_DEPT },
    { id: 16, name: 'ELEC-1DE', year_level: 1, dept: ELEC_DEPT },
    { id: 17, name: 'ELEC-2AE', year_level: 2, dept: ELEC_DEPT },
    { id: 22, name: 'ELEC-3BE', year_level: 3, dept: ELEC_DEPT },
  ]

  return specs.map((s) => ({
    id: s.id,
    name: s.name,
    year_level: s.year_level,
    academic_year: '2026-2027',
    semester_name: SEMESTER_BY_YEAR[s.year_level],
    department_id: s.dept.id,
    department: s.dept,
  }))
}

// Mirrors ScheduleApprovalController::index(): nested `section` has `department_id`
// (not eager-loaded `department`), while `/api/sections` supplies full `department`.
function buildTrackASchedules(sections) {
  const base = sections.map((sec, idx) => ({
    id: 100 + idx,
    section_id: sec.id,
    status: sec.name === 'BIT-1A' ? 'approved' : sec.name === 'ELEC-2DE' ? 'published' : 'draft',
    section: {
      id: sec.id,
      name: sec.name,
      year_level: sec.year_level,
      academic_year: sec.academic_year,
      semester_name: sec.semester_name,
      department_id: sec.department_id,
    },
  }))

  // Add one archived schedule for BIT-1A to verify Show Archived semantics.
  const bit1a = sections.find((s) => s.name === 'BIT-1A')
  base.push({
    id: 999,
    section_id: bit1a.id,
    status: 'archived',
    section: {
      id: bit1a.id,
      name: bit1a.name,
      year_level: bit1a.year_level,
      academic_year: bit1a.academic_year,
      semester_name: bit1a.semester_name,
      department_id: bit1a.department_id,
    },
  })

  return base
}

const DEFAULT_FILTERS = {
  academicYear: '',
  semester: '',
  status: '',
  showArchived: false,
  yearLevel: '',
  departmentId: '',
  sectionId: '',
}

test('1. Default state preserves all non-archived schedules in original order', () => {
  const sections = buildTrackASections()
  const schedules = buildTrackASchedules(sections)
  const result = filterReviewSchedules(schedules, sections, DEFAULT_FILTERS)

  assert.equal(result.length, 24)
  assert.equal(result.some((s) => s.status === 'archived'), false)
  assert.deepEqual(
    result.map((s) => s.id),
    schedules.filter((s) => s.status !== 'archived').map((s) => s.id),
  )
})

test('2-4. Year level filters select only First, Second, or Third Year schedules', () => {
  const sections = buildTrackASections()
  const schedules = buildTrackASchedules(sections)

  const yearOptions = getYearLevelOptions(sections)
  assert.deepEqual(yearOptions, [
    { value: '1', yearLevel: 1, label: 'First Year' },
    { value: '2', yearLevel: 2, label: 'Second Year' },
    { value: '3', yearLevel: 3, label: 'Third Year' },
  ])

  for (const year of [1, 2, 3]) {
    const filtered = filterReviewSchedules(schedules, sections, {
      ...DEFAULT_FILTERS,
      yearLevel: String(year),
    })
    assert.equal(filtered.length, 8)
    assert.ok(filtered.every((s) => s.section.year_level === year))
  }
})

test('5-6. Program/Department filters derive BIT and ELEC from metadata and filter accurately', () => {
  const sections = buildTrackASections()
  const schedules = buildTrackASchedules(sections)

  const deptOptions = getDepartmentOptions(sections)
  assert.deepEqual(deptOptions, [
    { value: '1', id: 1, code: 'BIT', name: 'Industrial Technology' },
    { value: '2', id: 2, code: 'ELEC', name: 'BindTech Electronics' },
  ])

  const bitOnly = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    departmentId: '1',
  })
  assert.equal(bitOnly.length, 12)
  assert.ok(bitOnly.every((s) => s.section.name.startsWith('BIT-')))

  const elecOnly = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    departmentId: '2',
  })
  assert.equal(elecOnly.length, 12)
  assert.ok(elecOnly.every((s) => s.section.name.startsWith('ELEC-')))
})

test('7-8. Individual BIT and ELEC section filters select by stable section ID', () => {
  const sections = buildTrackASections()
  const schedules = buildTrackASchedules(sections)

  const bit2b = sections.find((s) => s.name === 'BIT-2B')
  const bitFiltered = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    sectionId: String(bit2b.id),
  })
  assert.equal(bitFiltered.length, 1)
  assert.equal(bitFiltered[0].section_id, bit2b.id)
  assert.equal(bitFiltered[0].section.name, 'BIT-2B')

  const elec2de = sections.find((s) => s.name === 'ELEC-2DE')
  const elecFiltered = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    sectionId: String(elec2de.id),
  })
  assert.equal(elecFiltered.length, 1)
  assert.equal(elecFiltered[0].section_id, elec2de.id)
  assert.equal(elecFiltered[0].section.name, 'ELEC-2DE')
})

test('9-11. Year + Program, Program + Section, and Year + Program + Section combinations use logical AND', () => {
  const sections = buildTrackASections()
  const schedules = buildTrackASchedules(sections)

  const year2Elec = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    yearLevel: '2',
    departmentId: '2',
  })
  assert.equal(year2Elec.length, 4)
  assert.deepEqual(
    year2Elec.map((s) => s.section.name).sort(),
    ['ELEC-2AE', 'ELEC-2BE', 'ELEC-2CE', 'ELEC-2DE'],
  )

  const elec2de = sections.find((s) => s.name === 'ELEC-2DE')
  const progPlusSection = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    departmentId: '2',
    sectionId: String(elec2de.id),
  })
  assert.equal(progPlusSection.length, 1)
  assert.equal(progPlusSection[0].section.name, 'ELEC-2DE')

  const tripleMatch = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    yearLevel: '2',
    departmentId: '2',
    sectionId: String(elec2de.id),
    semester: '2nd Semester',
  })
  assert.equal(tripleMatch.length, 1)
  assert.equal(tripleMatch[0].section.name, 'ELEC-2DE')
})

test('12-14. Semester, Status, Academic Year, and Show Archived filters compose with new filters', () => {
  const sections = buildTrackASections()
  const schedules = buildTrackASchedules(sections)

  // Semester + Program
  const firstSemBit = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    academicYear: '2026-2027',
    semester: '1st Semester',
    departmentId: '1',
  })
  assert.equal(firstSemBit.length, 8)
  assert.ok(firstSemBit.every((s) => s.section.year_level === 1 || s.section.year_level === 3))

  // Status + Year + Program
  const approvedFirstYearBit = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    yearLevel: '1',
    departmentId: '1',
    status: 'approved',
  })
  assert.equal(approvedFirstYearBit.length, 1)
  assert.equal(approvedFirstYearBit[0].section.name, 'BIT-1A')

  // Show Archived preserves existing toggle semantics alongside section filter
  const bit1a = sections.find((s) => s.name === 'BIT-1A')
  const withoutArchived = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    sectionId: String(bit1a.id),
    showArchived: false,
  })
  assert.equal(withoutArchived.length, 1)

  const withArchived = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    sectionId: String(bit1a.id),
    showArchived: true,
  })
  assert.equal(withArchived.length, 2)
  assert.ok(withArchived.some((s) => s.status === 'archived'))
})

test('15. Invalid section selection resets safely when parent filters change', () => {
  const sections = buildTrackASections()
  const elec2de = sections.find((s) => s.name === 'ELEC-2DE')

  // Valid under Year 2 + ELEC
  const validOptions = getSectionFilterOptions(sections, {
    academicYear: '2026-2027',
    semester: '2nd Semester',
    yearLevel: '2',
    departmentId: '2',
  })
  assert.equal(sanitizeSelectedSectionId(String(elec2de.id), validOptions), String(elec2de.id))

  // Switching Program to BIT invalidates ELEC-2DE -> resets to ''
  const bitOptions = getSectionFilterOptions(sections, {
    academicYear: '2026-2027',
    semester: '2nd Semester',
    yearLevel: '2',
    departmentId: '1',
  })
  assert.equal(sanitizeSelectedSectionId(String(elec2de.id), bitOptions), '')

  // Switching Semester to 1st Semester invalidates Year 2 ELEC-2DE -> resets to ''
  const firstSemOptions = getSectionFilterOptions(sections, {
    academicYear: '2026-2027',
    semester: '1st Semester',
    yearLevel: '',
    departmentId: '2',
  })
  assert.equal(sanitizeSelectedSectionId(String(elec2de.id), firstSemOptions), '')
})

test('16. Contradictory/empty combinations return an empty list cleanly', () => {
  const sections = buildTrackASections()
  const schedules = buildTrackASchedules(sections)

  // Year 2 + 1st Semester has zero Track A sections
  const empty = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    yearLevel: '2',
    semester: '1st Semester',
  })
  assert.deepEqual(empty, [])
})

test('17. Section dropdown ordering is deterministic: Program -> Suffix -> Year Level', () => {
  const sections = buildTrackASections()
  const ordered = getSectionFilterOptions(sections, {
    academicYear: '',
    semester: '',
    yearLevel: '',
    departmentId: '',
  })

  assert.deepEqual(
    ordered.map((o) => o.label),
    [
      'BIT-1A — First Year',
      'BIT-2A — Second Year',
      'BIT-3A — Third Year',
      'BIT-1B — First Year',
      'BIT-2B — Second Year',
      'BIT-3B — Third Year',
      'BIT-1C — First Year',
      'BIT-2C — Second Year',
      'BIT-3C — Third Year',
      'BIT-1D — First Year',
      'BIT-2D — Second Year',
      'BIT-3D — Third Year',
      'ELEC-1AE — First Year',
      'ELEC-2AE — Second Year',
      'ELEC-3AE — Third Year',
      'ELEC-1BE — First Year',
      'ELEC-2BE — Second Year',
      'ELEC-3BE — Third Year',
      'ELEC-1CE — First Year',
      'ELEC-2CE — Second Year',
      'ELEC-3CE — Third Year',
      'ELEC-1DE — First Year',
      'ELEC-2DE — Second Year',
      'ELEC-3DE — Third Year',
    ],
  )
})

test('18. Filtering and option generation do not mutate schedule or section input arrays', () => {
  const sections = buildTrackASections()
  const schedules = buildTrackASchedules(sections)
  const sectionsSnapshot = JSON.stringify(sections)
  const schedulesSnapshot = JSON.stringify(schedules)

  Object.freeze(sections)
  Object.freeze(schedules)

  const opts = getSectionFilterOptions(sections, {
    academicYear: '2026-2027',
    semester: '',
    yearLevel: '',
    departmentId: '',
  })
  const filtered = filterReviewSchedules(schedules, sections, {
    ...DEFAULT_FILTERS,
    yearLevel: '2',
    departmentId: '2',
  })

  assert.equal(opts.length, 24)
  assert.equal(filtered.length, 4)
  assert.equal(JSON.stringify(sections), sectionsSnapshot)
  assert.equal(JSON.stringify(schedules), schedulesSnapshot)
})

test('AdminDashboard wires the production filter helpers and preserves existing controls', () => {
  const dashboard = readFileSync(resolve(frontendRoot, 'src/pages/AdminDashboard.tsx'), 'utf8')
  assert.match(dashboard, /from '\.\.\/utils\/scheduleReviewFilters'/)
  assert.match(dashboard, /aria-label="Year level"/)
  assert.match(dashboard, /aria-label="Program \/ Department"/)
  assert.match(dashboard, /aria-label="Section"/)
  assert.match(dashboard, /aria-label="Academic year"/)
  assert.match(dashboard, /aria-label="Semester"/)
  assert.match(dashboard, /aria-label="Status"/)
  assert.match(dashboard, /No schedules match the selected filters\./)
  assert.match(dashboard, /filteredSchedules\.map\(/)
})
