export type PrintableSession = {
  id: number
  day_of_week: number
  start_time: string
  end_time: string
  session_type: string
  subject_code: string
  subject_title: string
  room: string
  section: string
  section_year_level: number | null
  semester_name: string | null
  academic_year: string | null
  hours: number
}

export type TermSchedulePayload = {
  academic_year: string | null
  semester_name: string | null
  assigned_hours: number
  session_hours: number
  max_teaching_load: number
  utilization_percent: number | null
  hours_per_day: Record<string, number>
  distinct_sections: string[]
  sessions: PrintableSession[]
}

export type PrintableTermSection = {
  key: string
  academic_year: string | null
  semester_name: string | null
  heading: string
  sessions: PrintableSession[]
  distinct_sections: string[]
  assigned_hours: number
  session_hours: number
  max_teaching_load: number
  utilization_percent: number | null
  hours_per_day: Record<number, number>
  days: number[]
  slots: string[]
  grid: Map<string, PrintableSession[]>
}

export const DAY_LABELS: Record<number, string> = {
  1: 'Monday',
  2: 'Tuesday',
  3: 'Wednesday',
  4: 'Thursday',
  5: 'Friday',
  6: 'Saturday',
  7: 'Sunday',
}

export function getDayLabel(dayOfWeek: number | string): string {
  const day = Number(dayOfWeek)
  return DAY_LABELS[day] ?? `Day ${dayOfWeek}`
}

export function hourBucket(time: string): string {
  const [rawHour = '00'] = time.split(':')
  const paddedHour = rawHour.trim().padStart(2, '0')
  return `${paddedHour}:00`
}

function parseMinutes(time: string): number {
  const [rawHour = '0', rawMinute = '0'] = time.trim().split(':')
  const hours = Number.parseInt(rawHour, 10)
  const minutes = Number.parseInt(rawMinute, 10)
  if (Number.isNaN(hours) || Number.isNaN(minutes)) return 0
  return hours * 60 + minutes
}

function roundOneDecimal(value: number): number {
  return Math.round(value * 10) / 10
}

function semesterSortRank(semesterName: string | null): number {
  const normalized = (semesterName ?? '').trim().toLowerCase()
  switch (normalized) {
    case '1st semester':
    case 'first semester':
      return 1
    case '2nd semester':
    case 'second semester':
      return 2
    case '3rd semester':
    case 'third semester':
      return 3
    case 'summer':
    case 'summer term':
    case 'midyear':
    case 'midyear term':
      return 4
    default:
      return 5
  }
}

export function compareTerms(
  a: { academic_year: string | null; semester_name: string | null },
  b: { academic_year: string | null; semester_name: string | null },
): number {
  const yearA = (a.academic_year ?? '').trim()
  const yearB = (b.academic_year ?? '').trim()
  if (yearA !== yearB) return yearA.localeCompare(yearB)

  const rankDiff = semesterSortRank(a.semester_name) - semesterSortRank(b.semester_name)
  if (rankDiff !== 0) return rankDiff

  return (a.semester_name ?? '').trim().localeCompare((b.semester_name ?? '').trim())
}

/**
 * Compute unique occupied minutes within a single term using the exact same
 * per-weekday overlap/adjacency merging rule as backend WorkloadMerging.
 */
export function mergedMinutesForTermSessions(sessions: PrintableSession[]): number {
  const intervalsByDay = new Map<number, Array<[number, number]>>()

  for (const session of sessions) {
    const day = Number(session.day_of_week)
    const start = parseMinutes(session.start_time)
    const end = parseMinutes(session.end_time)

    if (day < 1 || day > 7 || end <= start) continue

    const list = intervalsByDay.get(day) ?? []
    list.push([start, end])
    intervalsByDay.set(day, list)
  }

  let totalMinutes = 0

  for (const intervals of intervalsByDay.values()) {
    intervals.sort((a, b) => a[0] - b[0])
    const merged: Array<[number, number]> = []

    for (const [start, end] of intervals) {
      if (merged.length === 0) {
        merged.push([start, end])
        continue
      }

      const last = merged[merged.length - 1]
      if (start <= last[1]) {
        last[1] = Math.max(last[1], end)
      } else {
        merged.push([start, end])
      }
    }

    for (const [start, end] of merged) {
      totalMinutes += end - start
    }
  }

  return totalMinutes
}

export function sortSessionsForWeek(sessions: PrintableSession[]): PrintableSession[] {
  return [...sessions]
    .map((s) => ({ ...s, day_of_week: Number(s.day_of_week) }))
    .sort((a, b) => {
      if (a.day_of_week !== b.day_of_week) return a.day_of_week - b.day_of_week
      if (a.start_time !== b.start_time) return a.start_time.localeCompare(b.start_time)
      if (a.end_time !== b.end_time) return a.end_time.localeCompare(b.end_time)
      return a.id - b.id
    })
}

export function buildTermGrid(termSessions: PrintableSession[]): {
  days: number[]
  slots: string[]
  grid: Map<string, PrintableSession[]>
} {
  const days = [...new Set(termSessions.map((s) => Number(s.day_of_week)))].sort((a, b) => a - b)
  const slots = [...new Set(termSessions.map((s) => hourBucket(s.start_time)))].sort()

  const grid = new Map<string, PrintableSession[]>()
  for (const session of termSessions) {
    const key = `${Number(session.day_of_week)}-${hourBucket(session.start_time)}`
    const bucket = grid.get(key)
    if (bucket) {
      bucket.push(session)
    } else {
      grid.set(key, [session])
    }
  }

  return { days, slots, grid }
}

export function formatTermHeading(academicYear: string | null, semesterName: string | null): string {
  const sem = semesterName?.trim() || 'Unspecified Semester'
  const ay = academicYear?.trim()
  return ay ? `${sem} · A.Y. ${ay}` : sem
}

/**
 * Group published faculty sessions into independent, deterministically ordered
 * per-term sections. Both the weekly grid and Weekly Load Summary derive from
 * the exact same `sessions` collection inside each term section.
 */
export function buildPrintableTermSections(
  sessions: PrintableSession[],
  maxTeachingLoad: number,
  apiTerms?: TermSchedulePayload[],
): PrintableTermSection[] {
  const sourceGroups: Array<{
    academic_year: string | null
    semester_name: string | null
    sessions: PrintableSession[]
    assigned_hours?: number
    session_hours?: number
    utilization_percent?: number | null
  }> = []

  if (Array.isArray(apiTerms) && apiTerms.length > 0) {
    for (const term of apiTerms) {
      sourceGroups.push({
        academic_year: term.academic_year,
        semester_name: term.semester_name,
        sessions: term.sessions,
        assigned_hours: term.assigned_hours,
        session_hours: term.session_hours,
        utilization_percent: term.utilization_percent,
      })
    }
  } else {
    const byKey = new Map<
      string,
      { academic_year: string | null; semester_name: string | null; sessions: PrintableSession[] }
    >()

    for (const session of sessions) {
      const key = `${session.academic_year ?? 'unknown'}::${session.semester_name ?? 'unknown'}`
      const existing = byKey.get(key)
      if (existing) {
        existing.sessions.push(session)
      } else {
        byKey.set(key, {
          academic_year: session.academic_year,
          semester_name: session.semester_name,
          sessions: [session],
        })
      }
    }

    sourceGroups.push(...byKey.values())
  }

  sourceGroups.sort(compareTerms)

  return sourceGroups.map((group) => {
    const sortedSessions = sortSessionsForWeek(group.sessions)
    const { days, slots, grid } = buildTermGrid(sortedSessions)

    const hoursPerDay: Record<number, number> = {}
    let computedSessionHours = 0
    for (const s of sortedSessions) {
      hoursPerDay[s.day_of_week] = roundOneDecimal((hoursPerDay[s.day_of_week] ?? 0) + s.hours)
      computedSessionHours += s.hours
    }

    const computedMergedHours = mergedMinutesForTermSessions(sortedSessions) / 60
    const assignedHours = group.assigned_hours ?? roundOneDecimal(computedMergedHours)
    const sessionHours = group.session_hours ?? roundOneDecimal(computedSessionHours)
    const utilizationPercent =
      group.utilization_percent !== undefined
        ? group.utilization_percent
        : maxTeachingLoad > 0
          ? roundOneDecimal((computedMergedHours / maxTeachingLoad) * 100)
          : null

    const distinctSections = [...new Set(sortedSessions.map((s) => s.section))]
    const key = `${group.academic_year ?? 'unknown'}::${group.semester_name ?? 'unknown'}`

    return {
      key,
      academic_year: group.academic_year,
      semester_name: group.semester_name,
      heading: formatTermHeading(group.academic_year, group.semester_name),
      sessions: sortedSessions,
      distinct_sections: distinctSections,
      assigned_hours: assignedHours,
      session_hours: sessionHours,
      max_teaching_load: maxTeachingLoad,
      utilization_percent: utilizationPercent,
      hours_per_day: hoursPerDay,
      days,
      slots,
      grid,
    }
  })
}
