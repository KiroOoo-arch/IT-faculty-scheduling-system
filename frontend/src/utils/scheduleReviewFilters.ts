export type DepartmentMeta = {
  id: number
  code: string
  name: string
}

export type ReviewSectionMeta = {
  id: number
  name: string
  year_level: number
  academic_year?: string
  semester_name: string
  department_id?: number | null
  department?: DepartmentMeta | null
}

export type ReviewScheduleRecord = {
  id: number
  section_id: number
  status: 'draft' | 'approved' | 'published' | 'archived'
  section?: ReviewSectionMeta | null
}

export type ScheduleReviewFilterState = {
  academicYear: string
  semester: string
  status: string
  showArchived: boolean
  yearLevel: string
  departmentId: string
  sectionId: string
}

export type YearLevelOption = {
  value: string
  yearLevel: number
  label: string
}

export type DepartmentOption = {
  value: string
  id: number
  code: string
  name: string
}

export type SectionFilterOption = {
  value: string
  id: number
  name: string
  label: string
  yearLevel: number
  departmentCode: string
  suffix: string
}

export function formatYearLevelLabel(yearLevel: number): string {
  switch (yearLevel) {
    case 1:
      return 'First Year'
    case 2:
      return 'Second Year'
    case 3:
      return 'Third Year'
    case 4:
      return 'Fourth Year'
    default:
      return `Year ${yearLevel}`
  }
}

export function parseSectionSuffix(sectionName: string): string {
  const trimmed = sectionName.trim()
  const match = /^[A-Za-z]+[- ]*\d+([A-Za-z]+)$/.exec(trimmed)
  if (match) {
    return match[1].toUpperCase()
  }
  return trimmed.toUpperCase()
}

export function formatSectionOptionLabel(section: Pick<ReviewSectionMeta, 'name' | 'year_level'>): string {
  return `${section.name} — ${formatYearLevelLabel(section.year_level)}`
}

export function buildSectionCatalogMap(
  sections: readonly ReviewSectionMeta[],
): Map<number, ReviewSectionMeta> {
  const map = new Map<number, ReviewSectionMeta>()
  for (const section of sections) {
    map.set(section.id, section)
  }
  return map
}

export function resolveScheduleSection(
  schedule: ReviewScheduleRecord,
  sectionMap: ReadonlyMap<number, ReviewSectionMeta>,
): ReviewSectionMeta | null {
  const catalogSection = sectionMap.get(schedule.section_id)
  if (catalogSection) {
    return catalogSection
  }
  return schedule.section ?? null
}

export function resolveSectionDepartmentId(section: ReviewSectionMeta | null): number | null {
  if (!section) return null
  if (section.department && typeof section.department.id === 'number') {
    return section.department.id
  }
  if (typeof section.department_id === 'number') {
    return section.department_id
  }
  return null
}

export function resolveSectionDepartmentCode(section: ReviewSectionMeta | null): string {
  return section?.department?.code ?? ''
}

export function compareReviewSections(a: ReviewSectionMeta, b: ReviewSectionMeta): number {
  const deptA = resolveSectionDepartmentCode(a)
  const deptB = resolveSectionDepartmentCode(b)
  if (deptA !== deptB) {
    if (!deptA) return 1
    if (!deptB) return -1
    return deptA.localeCompare(deptB)
  }

  const suffixA = parseSectionSuffix(a.name)
  const suffixB = parseSectionSuffix(b.name)
  if (suffixA !== suffixB) {
    return suffixA.localeCompare(suffixB)
  }

  if (a.year_level !== b.year_level) {
    return a.year_level - b.year_level
  }

  const nameCmp = a.name.localeCompare(b.name)
  if (nameCmp !== 0) {
    return nameCmp
  }

  return a.id - b.id
}

export function getYearLevelOptions(sections: readonly ReviewSectionMeta[]): YearLevelOption[] {
  const uniqueYears = new Set<number>()
  for (const section of sections) {
    if (Number.isInteger(section.year_level) && section.year_level > 0) {
      uniqueYears.add(section.year_level)
    }
  }

  return [...uniqueYears]
    .sort((a, b) => a - b)
    .map((yearLevel) => ({
      value: String(yearLevel),
      yearLevel,
      label: formatYearLevelLabel(yearLevel),
    }))
}

export function getDepartmentOptions(sections: readonly ReviewSectionMeta[]): DepartmentOption[] {
  const byId = new Map<number, DepartmentMeta>()
  for (const section of sections) {
    if (section.department && typeof section.department.id === 'number') {
      byId.set(section.department.id, section.department)
    }
  }

  return [...byId.values()]
    .sort((a, b) => a.code.localeCompare(b.code) || a.id - b.id)
    .map((dept) => ({
      value: String(dept.id),
      id: dept.id,
      code: dept.code,
      name: dept.name,
    }))
}

export function getSectionFilterOptions(
  sections: readonly ReviewSectionMeta[],
  criteria: Pick<ScheduleReviewFilterState, 'academicYear' | 'semester' | 'yearLevel' | 'departmentId'>,
): SectionFilterOption[] {
  const matching = sections.filter((section) => {
    if (criteria.academicYear && section.academic_year && section.academic_year !== criteria.academicYear) {
      return false
    }
    if (criteria.semester && section.semester_name !== criteria.semester) {
      return false
    }
    if (criteria.yearLevel && String(section.year_level) !== criteria.yearLevel) {
      return false
    }
    if (criteria.departmentId) {
      const deptId = resolveSectionDepartmentId(section)
      if (deptId === null || String(deptId) !== criteria.departmentId) {
        return false
      }
    }
    return true
  })

  return [...matching]
    .sort(compareReviewSections)
    .map((section) => ({
      value: String(section.id),
      id: section.id,
      name: section.name,
      label: formatSectionOptionLabel(section),
      yearLevel: section.year_level,
      departmentCode: resolveSectionDepartmentCode(section),
      suffix: parseSectionSuffix(section.name),
    }))
}

export function sanitizeSelectedSectionId(
  currentSectionId: string,
  availableOptions: readonly Pick<SectionFilterOption, 'value'>[],
): string {
  if (!currentSectionId) {
    return ''
  }
  const stillValid = availableOptions.some((opt) => opt.value === currentSectionId)
  return stillValid ? currentSectionId : ''
}

export function filterReviewSchedules<T extends ReviewScheduleRecord>(
  schedules: readonly T[],
  sections: readonly ReviewSectionMeta[],
  filters: ScheduleReviewFilterState,
): T[] {
  const sectionMap = buildSectionCatalogMap(sections)

  return schedules.filter((schedule) => {
    if (!filters.showArchived && schedule.status === 'archived') {
      return false
    }
    if (filters.status && schedule.status !== filters.status) {
      return false
    }

    const resolvedSection = resolveScheduleSection(schedule, sectionMap)

    if (filters.academicYear) {
      if (!resolvedSection || resolvedSection.academic_year !== filters.academicYear) {
        return false
      }
    }
    if (filters.semester) {
      if (!resolvedSection || resolvedSection.semester_name !== filters.semester) {
        return false
      }
    }
    if (filters.yearLevel) {
      if (!resolvedSection || String(resolvedSection.year_level) !== filters.yearLevel) {
        return false
      }
    }
    if (filters.departmentId) {
      const deptId = resolveSectionDepartmentId(resolvedSection)
      if (deptId === null || String(deptId) !== filters.departmentId) {
        return false
      }
    }
    if (filters.sectionId) {
      if (String(schedule.section_id) !== filters.sectionId) {
        return false
      }
    }

    return true
  })
}
