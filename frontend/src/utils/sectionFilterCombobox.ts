import {
  formatYearLevelLabel,
  type DepartmentOption,
  type SectionFilterOption,
} from './scheduleReviewFilters.ts'

export const SECTION_DROPDOWN_MAX_HEIGHT = 320
export const SECTION_DROPDOWN_GAP = 4
export const SECTION_DROPDOWN_VIEWPORT_MARGIN = 12
export const SECTION_DROPDOWN_MIN_COMFORTABLE_HEIGHT = 220
export const SECTION_DROPDOWN_DESIRED_TOP_MARGIN = 80
export const SECTION_DROPDOWN_MIN_WIDTH = 240
export const SECTION_DROPDOWN_MAX_WIDTH = 360

export type TriggerRectLike = {
  top: number
  bottom: number
  left: number
  right: number
  width: number
  height: number
}

export type DownwardDropdownPosition = {
  top: number
  left: number
  width: number
  maxHeight: number
  availableBelow: number
  placement: 'bottom'
}

export type ScrollAdjustmentResult = {
  needsScroll: boolean
  scrollDeltaY: number
  availableBelow: number
}

export type SectionOptionGroup = {
  yearLevel: number
  label: string
  options: SectionFilterOption[]
}

export type ComboboxSelectableItem = {
  value: string
  label: string
  isAllOption: boolean
  option?: SectionFilterOption
}

export type GroupedSectionSearchResult = {
  groups: SectionOptionGroup[]
  flatItems: ComboboxSelectableItem[]
  totalMatchingSections: number
}

export function compareOptionsWithinYearGroup(
  a: SectionFilterOption,
  b: SectionFilterOption,
): number {
  const deptA = a.departmentCode || ''
  const deptB = b.departmentCode || ''
  if (deptA !== deptB) {
    if (!deptA) return 1
    if (!deptB) return -1
    return deptA.localeCompare(deptB)
  }

  if (a.suffix !== b.suffix) {
    return a.suffix.localeCompare(b.suffix)
  }

  const nameCmp = a.name.localeCompare(b.name)
  if (nameCmp !== 0) {
    return nameCmp
  }

  return a.id - b.id
}

export function buildDepartmentNameMap(
  departments?: readonly Pick<DepartmentOption, 'code' | 'name'>[],
): Map<string, string> {
  const map = new Map<string, string>()
  if (!departments) return map
  for (const dept of departments) {
    if (dept.code) {
      map.set(dept.code.toUpperCase(), dept.name)
    }
  }
  return map
}

export function matchesSectionSearchQuery(
  option: SectionFilterOption,
  rawQuery: string,
  departmentNameByCode?: ReadonlyMap<string, string>,
): boolean {
  const trimmed = rawQuery.trim().toLowerCase()
  if (!trimmed) {
    return true
  }

  const tokens = trimmed.split(/\s+/).filter(Boolean)
  if (tokens.length === 0) {
    return true
  }

  const yearLabel = formatYearLevelLabel(option.yearLevel)
  const deptName = option.departmentCode
    ? (departmentNameByCode?.get(option.departmentCode.toUpperCase()) ?? '')
    : ''

  const haystack = [
    option.name,
    option.label,
    option.departmentCode,
    deptName,
    yearLabel,
    `year ${option.yearLevel}`,
    String(option.yearLevel),
  ]
    .join(' ')
    .toLowerCase()

  return tokens.every((token) => haystack.includes(token))
}

export function filterAndGroupSectionOptions(
  options: readonly SectionFilterOption[],
  rawQuery: string,
  departments?: readonly Pick<DepartmentOption, 'code' | 'name'>[],
): GroupedSectionSearchResult {
  const deptNameMap = buildDepartmentNameMap(departments)
  const trimmedQuery = rawQuery.trim().toLowerCase()

  const matching = options.filter((opt) =>
    matchesSectionSearchQuery(opt, rawQuery, deptNameMap),
  )

  const buckets = new Map<number, SectionFilterOption[]>()
  for (const opt of matching) {
    const existing = buckets.get(opt.yearLevel)
    if (existing) {
      existing.push(opt)
    } else {
      buckets.set(opt.yearLevel, [opt])
    }
  }

  const groups: SectionOptionGroup[] = [...buckets.keys()]
    .sort((a, b) => a - b)
    .map((yearLevel) => ({
      yearLevel,
      label: formatYearLevelLabel(yearLevel),
      options: [...(buckets.get(yearLevel) ?? [])].sort(compareOptionsWithinYearGroup),
    }))

  const flatItems: ComboboxSelectableItem[] = []
  const includeAllOption =
    !trimmedQuery ||
    trimmedQuery
      .split(/\s+/)
      .filter(Boolean)
      .every((token) => 'all sections'.includes(token))

  if (includeAllOption) {
    flatItems.push({
      value: '',
      label: 'All sections',
      isAllOption: true,
    })
  }

  for (const group of groups) {
    for (const opt of group.options) {
      flatItems.push({
        value: opt.value,
        label: opt.label,
        isAllOption: false,
        option: opt,
      })
    }
  }

  return {
    groups,
    flatItems,
    totalMatchingSections: matching.length,
  }
}

export function resolveTriggerDisplayLabel(
  selectedValue: string,
  options: readonly SectionFilterOption[],
): string {
  if (!selectedValue) {
    return 'All sections'
  }
  const match = options.find((opt) => opt.value === selectedValue)
  return match ? match.label : 'All sections'
}

export function computeScrollAdjustmentForDownwardOpen(params: {
  triggerRect: Pick<TriggerRectLike, 'top' | 'bottom'>
  viewportHeight: number
  minComfortableHeight?: number
  desiredTopMargin?: number
  gap?: number
  viewportMargin?: number
}): ScrollAdjustmentResult {
  const minComfortableHeight =
    params.minComfortableHeight ?? SECTION_DROPDOWN_MIN_COMFORTABLE_HEIGHT
  const desiredTopMargin = params.desiredTopMargin ?? SECTION_DROPDOWN_DESIRED_TOP_MARGIN
  const gap = params.gap ?? SECTION_DROPDOWN_GAP
  const viewportMargin = params.viewportMargin ?? SECTION_DROPDOWN_VIEWPORT_MARGIN

  const availableBelow = Math.max(
    0,
    params.viewportHeight - (params.triggerRect.bottom + gap) - viewportMargin,
  )

  if (availableBelow >= minComfortableHeight) {
    return {
      needsScroll: false,
      scrollDeltaY: 0,
      availableBelow,
    }
  }

  const neededSpace = minComfortableHeight - availableBelow
  const maxSafeScroll = Math.max(0, params.triggerRect.top - desiredTopMargin)
  const scrollDeltaY = Math.round(Math.min(neededSpace, maxSafeScroll))

  return {
    needsScroll: scrollDeltaY > 0,
    scrollDeltaY,
    availableBelow,
  }
}

export function computeDownwardDropdownPosition(params: {
  triggerRect: TriggerRectLike
  viewportWidth: number
  viewportHeight: number
  maxHeight?: number
  gap?: number
  viewportMargin?: number
  minWidth?: number
  maxWidth?: number
}): DownwardDropdownPosition {
  const maxHeightCap = params.maxHeight ?? SECTION_DROPDOWN_MAX_HEIGHT
  const gap = params.gap ?? SECTION_DROPDOWN_GAP
  const viewportMargin = params.viewportMargin ?? SECTION_DROPDOWN_VIEWPORT_MARGIN
  const minWidth = params.minWidth ?? SECTION_DROPDOWN_MIN_WIDTH
  const maxWidth = params.maxWidth ?? SECTION_DROPDOWN_MAX_WIDTH

  // Downward-only: top is ALWAYS directly below the trigger. Never flips upward.
  const top = Math.round(params.triggerRect.bottom + gap)
  const availableBelow = Math.max(0, Math.floor(params.viewportHeight - top - viewportMargin))
  const maxHeight = Math.min(maxHeightCap, availableBelow)

  const maxAllowedWidth = Math.max(160, params.viewportWidth - viewportMargin * 2)
  const desiredWidth = Math.max(params.triggerRect.width, minWidth)
  const width = Math.round(Math.min(desiredWidth, maxWidth, maxAllowedWidth))

  const maxLeft = Math.max(viewportMargin, params.viewportWidth - width - viewportMargin)
  const left = Math.round(Math.min(Math.max(params.triggerRect.left, viewportMargin), maxLeft))

  return {
    top,
    left,
    width,
    maxHeight,
    availableBelow,
    placement: 'bottom',
  }
}

export function getNextActiveIndex(
  currentIndex: number,
  itemCount: number,
  key: 'ArrowDown' | 'ArrowUp' | 'Home' | 'End',
): number {
  if (itemCount <= 0) {
    return -1
  }
  switch (key) {
    case 'Home':
      return 0
    case 'End':
      return itemCount - 1
    case 'ArrowDown':
      if (currentIndex < 0 || currentIndex >= itemCount - 1) {
        return 0
      }
      return currentIndex + 1
    case 'ArrowUp':
      if (currentIndex <= 0 || currentIndex >= itemCount) {
        return itemCount - 1
      }
      return currentIndex - 1
  }
}

export function findSelectedItemIndex(
  flatItems: readonly ComboboxSelectableItem[],
  selectedValue: string,
): number {
  if (flatItems.length === 0) {
    return -1
  }
  const idx = flatItems.findIndex((item) => item.value === selectedValue)
  return idx >= 0 ? idx : 0
}
