import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import {
  filterReviewSchedules,
  getDepartmentOptions,
  getSectionFilterOptions,
  sanitizeSelectedSectionId,
} from '../src/utils/scheduleReviewFilters.ts'
import {
  SECTION_DROPDOWN_GAP,
  SECTION_DROPDOWN_MAX_HEIGHT,
  SECTION_DROPDOWN_VIEWPORT_MARGIN,
  computeDownwardDropdownPosition,
  computeScrollAdjustmentForDownwardOpen,
  filterAndGroupSectionOptions,
  findSelectedItemIndex,
  getNextActiveIndex,
  resolveTriggerDisplayLabel,
} from '../src/utils/sectionFilterCombobox.ts'

const __dirname = dirname(fileURLToPath(import.meta.url))
const frontendRoot = resolve(__dirname, '..')

const BIT_DEPT = { id: 1, code: 'BIT', name: 'Industrial Technology' }
const ELEC_DEPT = { id: 2, code: 'ELEC', name: 'BindTech Electronics' }

function buildScrambledTrackASections() {
  const specs = [
    { id: 240, name: 'ELEC-3DE', year_level: 3, dept: ELEC_DEPT, sem: '1st Semester' },
    { id: 120, name: 'BIT-3D', year_level: 3, dept: BIT_DEPT, sem: '1st Semester' },
    { id: 180, name: 'ELEC-2BE', year_level: 2, dept: ELEC_DEPT, sem: '2nd Semester' },
    { id: 101, name: 'BIT-1A', year_level: 1, dept: BIT_DEPT, sem: '1st Semester' },
    { id: 130, name: 'ELEC-1AE', year_level: 1, dept: ELEC_DEPT, sem: '1st Semester' },
    { id: 106, name: 'BIT-2B', year_level: 2, dept: BIT_DEPT, sem: '2nd Semester' },
    { id: 200, name: 'ELEC-2DE', year_level: 2, dept: ELEC_DEPT, sem: '2nd Semester' },
    { id: 109, name: 'BIT-3A', year_level: 3, dept: BIT_DEPT, sem: '1st Semester' },
    { id: 102, name: 'BIT-1B', year_level: 1, dept: BIT_DEPT, sem: '1st Semester' },
    { id: 140, name: 'ELEC-1BE', year_level: 1, dept: ELEC_DEPT, sem: '1st Semester' },
    { id: 105, name: 'BIT-2A', year_level: 2, dept: BIT_DEPT, sem: '2nd Semester' },
    { id: 210, name: 'ELEC-3AE', year_level: 3, dept: ELEC_DEPT, sem: '1st Semester' },
    { id: 103, name: 'BIT-1C', year_level: 1, dept: BIT_DEPT, sem: '1st Semester' },
    { id: 107, name: 'BIT-2C', year_level: 2, dept: BIT_DEPT, sem: '2nd Semester' },
    { id: 111, name: 'BIT-3C', year_level: 3, dept: BIT_DEPT, sem: '1st Semester' },
    { id: 150, name: 'ELEC-1CE', year_level: 1, dept: ELEC_DEPT, sem: '1st Semester' },
    { id: 190, name: 'ELEC-2CE', year_level: 2, dept: ELEC_DEPT, sem: '2nd Semester' },
    { id: 230, name: 'ELEC-3CE', year_level: 3, dept: ELEC_DEPT, sem: '1st Semester' },
    { id: 104, name: 'BIT-1D', year_level: 1, dept: BIT_DEPT, sem: '1st Semester' },
    { id: 108, name: 'BIT-2D', year_level: 2, dept: BIT_DEPT, sem: '2nd Semester' },
    { id: 110, name: 'BIT-3B', year_level: 3, dept: BIT_DEPT, sem: '1st Semester' },
    { id: 160, name: 'ELEC-1DE', year_level: 1, dept: ELEC_DEPT, sem: '1st Semester' },
    { id: 170, name: 'ELEC-2AE', year_level: 2, dept: ELEC_DEPT, sem: '2nd Semester' },
    { id: 220, name: 'ELEC-3BE', year_level: 3, dept: ELEC_DEPT, sem: '1st Semester' },
  ]
  return specs.map((s) => ({
    id: s.id,
    name: s.name,
    year_level: s.year_level,
    academic_year: '2026-2027',
    semester_name: s.sem,
    department_id: s.dept.id,
    department: s.dept,
  }))
}

function buildOptionsAndDepartments() {
  const sections = buildScrambledTrackASections()
  const options = getSectionFilterOptions(sections, {
    academicYear: '',
    semester: '',
    yearLevel: '',
    departmentId: '',
  })
  const departments = getDepartmentOptions(sections)
  return { sections, options, departments }
}

test('Group ordering: First Year, Second Year, Third Year with deterministic BIT then ELEC suffix order', () => {
  const { options, departments } = buildOptionsAndDepartments()
  const result = filterAndGroupSectionOptions(options, '', departments)

  assert.equal(result.groups.length, 3)
  assert.deepEqual(
    result.groups.map((g) => g.label),
    ['First Year', 'Second Year', 'Third Year'],
  )
  assert.deepEqual(
    result.groups[0].options.map((o) => o.name),
    ['BIT-1A', 'BIT-1B', 'BIT-1C', 'BIT-1D', 'ELEC-1AE', 'ELEC-1BE', 'ELEC-1CE', 'ELEC-1DE'],
  )
  assert.deepEqual(
    result.groups[1].options.map((o) => o.name),
    ['BIT-2A', 'BIT-2B', 'BIT-2C', 'BIT-2D', 'ELEC-2AE', 'ELEC-2BE', 'ELEC-2CE', 'ELEC-2DE'],
  )
  assert.deepEqual(
    result.groups[2].options.map((o) => o.name),
    ['BIT-3A', 'BIT-3B', 'BIT-3C', 'BIT-3D', 'ELEC-3AE', 'ELEC-3BE', 'ELEC-3CE', 'ELEC-3DE'],
  )
  // Includes "All sections" at index 0 followed by all 24 grouped sections
  assert.equal(result.flatItems.length, 25)
  assert.equal(result.flatItems[0].value, '')
  assert.equal(result.flatItems[0].label, 'All sections')
})

test('Search matches section code, department code/name, year level, and multi-token queries', () => {
  const { options, departments } = buildOptionsAndDepartments()

  // Section code match
  const byCode = filterAndGroupSectionOptions(options, 'bit-2b', departments)
  assert.equal(byCode.totalMatchingSections, 1)
  assert.equal(byCode.flatItems[0].value, '106')
  assert.equal(byCode.flatItems[0].option.name, 'BIT-2B')

  // Department code match
  const byDeptCode = filterAndGroupSectionOptions(options, 'ELEC', departments)
  assert.equal(byDeptCode.totalMatchingSections, 12)
  assert.ok(byDeptCode.groups.every((g) => g.options.every((o) => o.departmentCode === 'ELEC')))

  // Department full name match
  const byDeptName = filterAndGroupSectionOptions(options, 'Industrial Technology', departments)
  assert.equal(byDeptName.totalMatchingSections, 12)
  assert.ok(byDeptName.groups.every((g) => g.options.every((o) => o.departmentCode === 'BIT')))

  // Year level match
  const byYear = filterAndGroupSectionOptions(options, 'Third Year', departments)
  assert.equal(byYear.totalMatchingSections, 8)
  assert.deepEqual(byYear.groups.map((g) => g.yearLevel), [3])

  // Multi-token department + year match
  const combined = filterAndGroupSectionOptions(options, 'second elec', departments)
  assert.equal(combined.totalMatchingSections, 4)
  assert.deepEqual(
    combined.groups[0].options.map((o) => o.name),
    ['ELEC-2AE', 'ELEC-2BE', 'ELEC-2CE', 'ELEC-2DE'],
  )
})

test('Stable section IDs are preserved as option values without hardcoding', () => {
  const { sections, options, departments } = buildOptionsAndDepartments()
  const result = filterAndGroupSectionOptions(options, 'ELEC-2DE', departments)

  const expected = sections.find((s) => s.name === 'ELEC-2DE')
  assert.equal(result.flatItems.length, 1)
  assert.equal(result.flatItems[0].value, String(expected.id))
  assert.equal(result.flatItems[0].option.id, expected.id)
})

test('Empty search results return zero groups and zero selectable items', () => {
  const { options, departments } = buildOptionsAndDepartments()
  const empty = filterAndGroupSectionOptions(options, 'NONEXISTENT-9Z', departments)

  assert.equal(empty.totalMatchingSections, 0)
  assert.deepEqual(empty.groups, [])
  assert.deepEqual(empty.flatItems, [])
})

test('Dropdown opens strictly below trigger, caps maxHeight at 320px, and never flips above', () => {
  // Plenty of space below
  const abundant = computeDownwardDropdownPosition({
    triggerRect: { top: 200, bottom: 236, left: 400, right: 580, width: 180, height: 36 },
    viewportWidth: 1280,
    viewportHeight: 900,
  })
  assert.equal(abundant.placement, 'bottom')
  assert.equal(abundant.top, 236 + SECTION_DROPDOWN_GAP)
  assert.ok(abundant.top > 236)
  assert.equal(abundant.maxHeight, SECTION_DROPDOWN_MAX_HEIGHT)
  assert.equal(abundant.maxHeight, 320)

  // Tight space near bottom of viewport: MUST stay below and shrink maxHeight, NEVER flip above
  const nearBottom = computeDownwardDropdownPosition({
    triggerRect: { top: 560, bottom: 596, left: 400, right: 580, width: 180, height: 36 },
    viewportWidth: 1280,
    viewportHeight: 760,
  })
  assert.equal(nearBottom.placement, 'bottom')
  assert.equal(nearBottom.top, 596 + SECTION_DROPDOWN_GAP)
  assert.ok(nearBottom.top > 596)
  const expectedSpace = 760 - (596 + SECTION_DROPDOWN_GAP) - SECTION_DROPDOWN_VIEWPORT_MARGIN
  assert.equal(nearBottom.maxHeight, expectedSpace)
  assert.ok(nearBottom.maxHeight < SECTION_DROPDOWN_MAX_HEIGHT)
  assert.ok(nearBottom.top + nearBottom.maxHeight <= 760 - SECTION_DROPDOWN_VIEWPORT_MARGIN)

  // Trigger at right edge stays horizontally within viewport
  const rightEdge = computeDownwardDropdownPosition({
    triggerRect: { top: 200, bottom: 236, left: 1180, right: 1260, width: 80, height: 36 },
    viewportWidth: 1280,
    viewportHeight: 900,
  })
  assert.equal(rightEdge.placement, 'bottom')
  assert.ok(rightEdge.left + rightEdge.width <= 1280 - SECTION_DROPDOWN_VIEWPORT_MARGIN)
})

test('Viewport repositioning scrolls only when insufficient space exists below and stays bounded', () => {
  // Sufficient room below: no scroll jump
  const plenty = computeScrollAdjustmentForDownwardOpen({
    triggerRect: { top: 200, bottom: 236 },
    viewportHeight: 900,
  })
  assert.equal(plenty.needsScroll, false)
  assert.equal(plenty.scrollDeltaY, 0)

  // Insufficient room below: bounded downward scroll requested
  const tight = computeScrollAdjustmentForDownwardOpen({
    triggerRect: { top: 620, bottom: 656 },
    viewportHeight: 760,
  })
  assert.equal(tight.needsScroll, true)
  assert.ok(tight.scrollDeltaY > 0)
  // After scrolling up by scrollDeltaY, trigger top remains >= desiredTopMargin (80)
  assert.ok(620 - tight.scrollDeltaY >= 80)

  // Trigger already near top of a very short viewport: bounded so trigger is not pushed off top
  const veryShort = computeScrollAdjustmentForDownwardOpen({
    triggerRect: { top: 70, bottom: 106 },
    viewportHeight: 240,
  })
  assert.equal(veryShort.needsScroll, false)
  assert.equal(veryShort.scrollDeltaY, 0)
})

test('Selection display label and reopening active index reflect current selected section', () => {
  const { options, departments } = buildOptionsAndDepartments()
  const grouped = filterAndGroupSectionOptions(options, '', departments)

  assert.equal(resolveTriggerDisplayLabel('', options), 'All sections')
  assert.equal(resolveTriggerDisplayLabel('106', options), 'BIT-2B — Second Year')
  assert.equal(resolveTriggerDisplayLabel('999999', options), 'All sections')

  const idxAll = findSelectedItemIndex(grouped.flatItems, '')
  assert.equal(idxAll, 0)

  const idxBit2b = findSelectedItemIndex(grouped.flatItems, '106')
  assert.ok(idxBit2b > 0)
  assert.equal(grouped.flatItems[idxBit2b].value, '106')
})

test('Keyboard navigation supports ArrowDown, ArrowUp, Home, End, and empty lists', () => {
  assert.equal(getNextActiveIndex(-1, 5, 'ArrowDown'), 0)
  assert.equal(getNextActiveIndex(0, 5, 'ArrowDown'), 1)
  assert.equal(getNextActiveIndex(4, 5, 'ArrowDown'), 0)

  assert.equal(getNextActiveIndex(-1, 5, 'ArrowUp'), 4)
  assert.equal(getNextActiveIndex(0, 5, 'ArrowUp'), 4)
  assert.equal(getNextActiveIndex(2, 5, 'ArrowUp'), 1)

  assert.equal(getNextActiveIndex(3, 5, 'Home'), 0)
  assert.equal(getNextActiveIndex(1, 5, 'End'), 4)

  assert.equal(getNextActiveIndex(-1, 0, 'ArrowDown'), -1)
  assert.equal(getNextActiveIndex(0, 0, 'Home'), -1)
})

test('Existing filter logic remains unchanged and does not mutate schedule objects', () => {
  const { sections, options, departments } = buildOptionsAndDepartments()
  const schedules = sections.map((sec, idx) => ({
    id: 500 + idx,
    section_id: sec.id,
    status: 'draft',
    section: {
      id: sec.id,
      name: sec.name,
      year_level: sec.year_level,
      academic_year: sec.academic_year,
      semester_name: sec.semester_name,
      department_id: sec.department_id,
    },
  }))

  const snapshot = JSON.stringify(schedules)
  schedules.forEach((s) => Object.freeze(s))
  Object.freeze(schedules)

  const searchRes = filterAndGroupSectionOptions(options, 'BIT-2B', departments)
  const selectedId = searchRes.flatItems[0].value

  const filtered = filterReviewSchedules(schedules, sections, {
    academicYear: '2026-2027',
    semester: '2nd Semester',
    status: '',
    showArchived: false,
    yearLevel: '2',
    departmentId: '1',
    sectionId: selectedId,
  })

  assert.equal(filtered.length, 1)
  assert.equal(filtered[0].section_id, 106)
  assert.equal(JSON.stringify(schedules), snapshot)

  // Parent filter invalidation still resets sectionId cleanly
  const firstYearOpts = getSectionFilterOptions(sections, {
    academicYear: '2026-2027',
    semester: '1st Semester',
    yearLevel: '1',
    departmentId: '1',
  })
  assert.equal(sanitizeSelectedSectionId(selectedId, firstYearOpts), '')
})

test('SectionFilterCombobox and AdminDashboard implement required portal, a11y, Escape, and outside-click semantics', () => {
  const combobox = readFileSync(
    resolve(frontendRoot, 'src/components/SectionFilterCombobox.tsx'),
    'utf8',
  )
  const dashboard = readFileSync(
    resolve(frontendRoot, 'src/pages/AdminDashboard.tsx'),
    'utf8',
  )

  // Portal + fixed downward positioning + internal vertical scrolling
  assert.match(combobox, /createPortal\(/)
  assert.match(combobox, /position:\s*'fixed'/)
  assert.match(combobox, /overflow-y-auto/)
  assert.match(combobox, /computeDownwardDropdownPosition/)
  assert.match(combobox, /computeScrollAdjustmentForDownwardOpen/)

  // Accessibility & keyboard/mouse interactions
  assert.match(combobox, /role="combobox"/)
  assert.match(combobox, /aria-expanded=\{isOpen\}/)
  assert.match(combobox, /aria-controls=\{listboxId\}/)
  assert.match(combobox, /role="listbox"/)
  assert.match(combobox, /role="option"/)
  assert.match(combobox, /aria-selected=/)
  assert.match(combobox, /placeholder="Search section\.\.\."/)
  assert.match(combobox, /aria-label="Search sections"/)
  assert.match(combobox, /event\.key === 'Escape'/)
  assert.match(combobox, /event\.key === 'Enter'/)
  assert.match(combobox, /event\.key === 'Tab'/)
  assert.match(combobox, /document\.addEventListener\('mousedown', handlePointerDown\)/)

  // AdminDashboard uses SectionFilterCombobox only for Section filter and preserves all other filters
  assert.match(dashboard, /import SectionFilterCombobox from '\.\.\/components\/SectionFilterCombobox'/)
  assert.match(dashboard, /<SectionFilterCombobox[\s\S]*?aria-label="Section"/)
  assert.match(dashboard, /aria-label="Academic year"/)
  assert.match(dashboard, /aria-label="Year level"/)
  assert.match(dashboard, /aria-label="Program \/ Department"/)
  assert.match(dashboard, /aria-label="Semester"/)
  assert.match(dashboard, /aria-label="Status"/)
  assert.match(dashboard, /Reset filters/)
})

test('Accessibility regression: single coherent combobox on focused search input, valid active-descendant, and non-tabbable options', () => {
  const combobox = readFileSync(
    resolve(frontendRoot, 'src/components/SectionFilterCombobox.tsx'),
    'utf8',
  )

  // Exactly one role="combobox" in the component, attached to the focused search <input>
  const comboboxRoleMatches = combobox.match(/role="combobox"/g) ?? []
  assert.equal(comboboxRoleMatches.length, 1)
  assert.match(
    combobox,
    /<input[\s\S]*?ref=\{searchInputRef\}[\s\S]*?role="combobox"[\s\S]*?aria-expanded=\{isOpen\}[\s\S]*?aria-haspopup="listbox"[\s\S]*?aria-autocomplete="list"[\s\S]*?aria-label="Search sections"[\s\S]*?aria-controls=\{listboxId\}[\s\S]*?aria-activedescendant=\{activeOptionId\}/,
  )

  // Trigger button acts as disclosure control without duplicating role="combobox"
  const triggerMatch = combobox.match(/<button[\s\S]*?ref=\{triggerRef\}[\s\S]*?>/)
  assert.ok(triggerMatch, 'Trigger button should exist')
  assert.doesNotMatch(triggerMatch[0], /role="combobox"/)
  assert.match(triggerMatch[0], /aria-expanded=\{isOpen\}/)
  assert.match(triggerMatch[0], /aria-controls=\{listboxId\}/)
  assert.match(triggerMatch[0], /aria-haspopup="listbox"/)

  // activeOptionId is strictly bounded to rendered option indices and matches option element IDs
  assert.match(
    combobox,
    /isOpen && activeIndex >= 0 && activeIndex < groupedResult\.flatItems\.length[\s\S]*?\$\{instanceId\}-opt-\$\{activeIndex\}/,
  )
  assert.match(combobox, /id=\{`\$\{instanceId\}-opt-\$\{allItemIndex\}`\}/)
  assert.match(combobox, /id=\{itemIdx >= 0 \? `\$\{instanceId\}-opt-\$\{itemIdx\}` : undefined\}/)

  // Every role="option" button is excluded from sequential Tab order via tabIndex={-1}
  const optionRoleMatches = combobox.match(/role="option"/g) ?? []
  const optionTabIndexMatches = combobox.match(/role="option"\s+tabIndex=\{-1\}/g) ?? []
  assert.equal(optionRoleMatches.length, 2)
  assert.equal(optionTabIndexMatches.length, optionRoleMatches.length)
})

test('Accessibility regression: Tab closes cleanly along trigger order, Escape restores trigger focus, and outside click does not steal focus', () => {
  const combobox = readFileSync(
    resolve(frontendRoot, 'src/components/SectionFilterCombobox.tsx'),
    'utf8',
  )

  // Tab resolves adjacent tabbable control relative to triggerRef (excluding portal panel), closes without restoring trigger focus when adjacent exists
  assert.match(combobox, /function findAdjacentTabbableElement\(/)
  assert.match(combobox, /if \(panelEl\?\.contains\(el\)\) return false/)
  assert.match(
    combobox,
    /if \(event\.key === 'Tab'\)[\s\S]*?findAdjacentTabbableElement\(triggerEl, panelRef\.current, event\.shiftKey \? 'prev' : 'next'\)[\s\S]*?closeMenu\(false\)[\s\S]*?adjacent\.focus\(\)/,
  )

  // Escape closes and restores focus to trigger
  assert.match(
    combobox,
    /if \(event\.key === 'Escape'\)[\s\S]*?event\.preventDefault\(\)[\s\S]*?closeMenu\(true\)/,
  )

  // Outside click closes with restoreFocus=false so clicked destination keeps focus
  assert.match(
    combobox,
    /function handlePointerDown[\s\S]*?closeMenu\(false\)/,
  )

  // Enter selects active option and restores focus predictably via handleSelectValue -> closeMenu(true)
  assert.match(
    combobox,
    /if \(event\.key === 'Enter'\)[\s\S]*?handleSelectValue\(items\[activeIndex\]\.value\)/,
  )
  assert.match(
    combobox,
    /const handleSelectValue = useCallback\([\s\S]*?onChange\(nextValue\)[\s\S]*?closeMenu\(true\)/,
  )
})
