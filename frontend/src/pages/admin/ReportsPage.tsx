import { useEffect, useState, useCallback, useRef } from 'react'
import { useAuth, API_BASE_URL, apiFetch } from '../../context/auth'

type FacultyWorkload = {
  faculty_id: number
  name: string
  faculty_type: string
  academic_year: string | null
  semester_name: string | null
  assigned_hours: number
  max_teaching_load: number
  utilization_percent: number | null
  subjects: string[]
}

type RoomUtil = {
  room_id: number
  name: string
  type: string
  capacity: number
  booked_hours_per_week: number
}

/**
 * One entry in a generation log's unscheduled list.
 *
 * The engine reports every session it could not place; the API enriches each
 * with its subject's code and title, and the reason explains the refusal. Logs
 * written before that enrichment hold a bare string instead of an object, so
 * both shapes are accepted here.
 */
type UnscheduledSession =
  | string
  | {
      subject_id?: number | null
      subject_code?: string | null
      subject_title?: string | null
      session_type?: string | null
      reason?: string | null
    }

type ConflictLog = {
  id: number
  section: string
  status: string
  message: string
  unscheduled_sessions: UnscheduledSession[] | null
  requested_by: string
  created_at: string
}

type ScheduleStatusItem = {
  status: string
  count: number
}

type SectionSummaryItem = {
  section_id: number
  name: string
  year_level: number
  academic_year: string
  semester_name: string
  total_sessions: number
  total_hours: number
  faculty_count: number
  subjects_count: number
}

type Tab = 'overview' | 'faculty' | 'rooms' | 'sections' | 'conflicts'

type ReportsFetchResult = {
  scheduleStatus?: { statuses: ScheduleStatusItem[]; total: number }
  facultyWorkload?: FacultyWorkload[]
  rooms?: RoomUtil[]
  sectionSummary?: SectionSummaryItem[]
  conflicts?: ConflictLog[]
  failures: string[]
}

async function fetchReportsData(
  authHeaders: Record<string, string>,
  signal: AbortSignal,
): Promise<ReportsFetchResult> {
  const [statusRes, facRes, roomRes, secRes, conRes] = await Promise.all([
    apiFetch(`${API_BASE_URL}/reports/schedule-status`, { headers: authHeaders, signal }),
    apiFetch(`${API_BASE_URL}/reports/faculty-workload`, { headers: authHeaders, signal }),
    apiFetch(`${API_BASE_URL}/reports/room-utilization`, { headers: authHeaders, signal }),
    apiFetch(`${API_BASE_URL}/reports/section-summary`, { headers: authHeaders, signal }),
    apiFetch(`${API_BASE_URL}/reports/conflicts`, { headers: authHeaders, signal }),
  ])

  // A non-OK response is a failure, not an empty dataset. Collect every
  // failed endpoint so one bad response is never silently presented as a
  // complete report.
  const result: ReportsFetchResult = { failures: [] }

  if (statusRes.ok) {
    const data = await statusRes.json()
    result.scheduleStatus = {
      statuses: data.statuses || [],
      total: data.total || 0,
    }
  } else {
    result.failures.push(`schedule status (HTTP ${statusRes.status})`)
  }

  if (facRes.ok) {
    const data = await facRes.json()
    result.facultyWorkload = Array.isArray(data) ? data : []
  } else {
    // An empty roster and a failed request would look identical in the
    // table; name the failure so the two are never confused.
    result.failures.push(`faculty workload (HTTP ${facRes.status})`)
  }

  if (roomRes.ok) {
    const data = await roomRes.json()
    result.rooms = Array.isArray(data) ? data : []
  } else {
    result.failures.push(`room utilization (HTTP ${roomRes.status})`)
  }

  if (secRes.ok) {
    const data = await secRes.json()
    result.sectionSummary = Array.isArray(data) ? data : []
  } else {
    result.failures.push(`section summary (HTTP ${secRes.status})`)
  }

  if (conRes.ok) {
    const data = await conRes.json()
    result.conflicts = Array.isArray(data) ? data : []
  } else {
    result.failures.push(`generation logs (HTTP ${conRes.status})`)
  }

  return result
}

export default function ReportsPage() {
  const { token, logout } = useAuth()
  const [activeTab, setActiveTab] = useState<Tab>('overview')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  // Data states
  const [scheduleStatus, setScheduleStatus] = useState<ScheduleStatusItem[]>([])
  const [totalSchedules, setTotalSchedules] = useState(0)
  const [facultyWorkload, setFacultyWorkload] = useState<FacultyWorkload[]>([])
  const [rooms, setRooms] = useState<RoomUtil[]>([])
  const [sectionSummary, setSectionSummary] = useState<SectionSummaryItem[]>([])
  const [conflicts, setConflicts] = useState<ConflictLog[]>([])
  // Which generation-log entries have their raw JSON inspector open. Collapsed
  // by default, so the log reads as prose until someone wants the exact payload.
  const [rawOpen, setRawOpen] = useState<Record<number, boolean>>({})
  const requestIdRef = useRef(0)
  const abortControllerRef = useRef<AbortController | null>(null)

  const headers = useCallback(function headers() {
    return {
      Authorization: `Bearer ${token}`,
      'Accept': 'application/json',
      'Content-Type': 'application/json',
    }
  }, [token])

  const applyReportsResult = useCallback((result: ReportsFetchResult) => {
    if (result.scheduleStatus) {
      setScheduleStatus(result.scheduleStatus.statuses)
      setTotalSchedules(result.scheduleStatus.total)
    }
    if (result.facultyWorkload) {
      setFacultyWorkload(result.facultyWorkload)
    }
    if (result.rooms) {
      setRooms(result.rooms)
    }
    if (result.sectionSummary) {
      setSectionSummary(result.sectionSummary)
    }
    if (result.conflicts) {
      setConflicts(result.conflicts)
    }
    setError(result.failures.length > 0 ? `Failed to load: ${result.failures.join(', ')}.` : '')
  }, [])

  const fetchAll = useCallback(async () => {
    abortControllerRef.current?.abort()
    const controller = new AbortController()
    abortControllerRef.current = controller
    const requestId = ++requestIdRef.current

    // A retry must be able to clear a stale error from the previous attempt;
    // if this attempt fails again the branches below set a fresh message.
    setError('')
    try {
      const result = await fetchReportsData(headers(), controller.signal)
      if (controller.signal.aborted || requestIdRef.current !== requestId) return
      applyReportsResult(result)
    } catch (err) {
      if (controller.signal.aborted || requestIdRef.current !== requestId) return
      // Thrown by fetch (network) or by a .json() body (malformed payload).
      const detail = err instanceof Error ? err.message : String(err)
      setError(`Failed to load reports: ${detail}`)
    } finally {
      if (!controller.signal.aborted && requestIdRef.current === requestId) {
        if (abortControllerRef.current === controller) {
          abortControllerRef.current = null
        }
        setLoading(false)
      }
    }
  }, [headers, applyReportsResult])

  useEffect(() => {
    abortControllerRef.current?.abort()
    const controller = new AbortController()
    abortControllerRef.current = controller
    const requestId = ++requestIdRef.current

    async function loadReports() {
      try {
        const result = await fetchReportsData(headers(), controller.signal)
        if (controller.signal.aborted || requestIdRef.current !== requestId) return
        applyReportsResult(result)
      } catch (err) {
        if (controller.signal.aborted || requestIdRef.current !== requestId) return
        // Thrown by fetch (network) or by a .json() body (malformed payload).
        const detail = err instanceof Error ? err.message : String(err)
        setError(`Failed to load reports: ${detail}`)
      } finally {
        if (!controller.signal.aborted && requestIdRef.current === requestId) {
          if (abortControllerRef.current === controller) {
            abortControllerRef.current = null
          }
          setLoading(false)
        }
      }
    }

    void loadReports()

    return () => {
      controller.abort()
      abortControllerRef.current?.abort()
      abortControllerRef.current = null
    }
  }, [headers, applyReportsResult])

  async function clearGenerationLogs() {
    if (!confirm('Delete the entire schedule generation history? This cannot be undone.')) return
    try {
      const res = await apiFetch(`${API_BASE_URL}/reports/conflicts`, {
        method: 'DELETE',
        headers: headers(),
      })
      const data = await res.json().catch(() => ({}))
      if (!res.ok) throw new Error(data.message || 'Failed to clear history')
      setConflicts([])
    } catch (err) {
      alert(err instanceof Error ? err.message : 'Failed to clear history')
    }
  }

  function statusColor(status: string) {
    switch (status) {
      case 'published': return 'bg-green-100 text-green-700'
      case 'approved': return 'bg-blue-100 text-blue-700'
      case 'draft': return 'bg-yellow-100 text-yellow-700'
      case 'archived': return 'bg-gray-100 text-gray-500'
      case 'optimal': return 'bg-green-100 text-green-700'
      case 'partial': return 'bg-yellow-100 text-yellow-700'
      case 'failure': return 'bg-red-100 text-red-700'
      default: return 'bg-gray-100 text-gray-500'
    }
  }

  const tabs: { key: Tab; label: string; icon: string }[] = [
    { key: 'overview', label: 'Overview', icon: '📊' },
    { key: 'faculty', label: 'Faculty Load', icon: '👨‍🏫' },
    { key: 'rooms', label: 'Room Usage', icon: '🏫' },
    { key: 'sections', label: 'Sections', icon: '📋' },
    { key: 'conflicts', label: 'Generation Logs', icon: '⚠️' },
  ]

  return (
    <div className="min-h-screen bg-gray-100 p-8">
      <div className="max-w-6xl mx-auto">
        {/* Header */}
        <div className="flex justify-between items-center mb-6">
          <div>
            <h1 className="text-2xl font-bold text-gray-800">📈 Reports</h1>
            <p className="text-gray-500">Schedule analytics and summaries</p>
          </div>
          <div className="flex gap-3">
            <a href="/admin" className="btn-navy-outline">
              ← Dashboard
            </a>
            <button onClick={logout} className="btn-navy-outline">
              Log out
            </button>
          </div>
        </div>

        {/* Tab Navigation */}
        <div className="flex gap-2 mb-6 flex-wrap">
          {tabs.map((tab) => (
            <button
              key={tab.key}
              onClick={() => setActiveTab(tab.key)}
              className={`px-4 py-2 rounded-md text-sm font-medium transition ${
                activeTab === tab.key
                  ? 'bg-blue-600 text-white'
                  : 'bg-white text-gray-600 hover:bg-gray-200 border border-gray-200'
              }`}
            >
              {tab.icon} {tab.label}
            </button>
          ))}
        </div>

        {loading && (
          <div className="bg-white rounded-lg shadow-md p-8 text-center">
            <p className="text-gray-500 text-lg">Loading reports...</p>
          </div>
        )}

        {error && (
          <div className="bg-red-50 border border-red-200 rounded-lg p-4 text-red-700">
            ❌ {error}
            <button
              onClick={() => void fetchAll()}
              className="mt-2 inline-block bg-blue-600 text-white px-3 py-1 rounded text-xs hover:bg-blue-700 transition whitespace-nowrap"
            >
              Retry
            </button>
          </div>
        )}

        {!loading && !error && (
          <>
            {/* ========== OVERVIEW TAB ========== */}
            {activeTab === 'overview' && (
              <div className="space-y-6">
                {/* Schedule Status Cards */}
                <div className="bg-white rounded-lg shadow-md p-6">
                  <h2 className="text-lg font-semibold text-gray-800 mb-4">Schedule Status Overview</h2>
                  <div className="grid grid-cols-2 md:grid-cols-5 gap-4 mb-4">
                    {scheduleStatus.map((s) => (
                      <div key={s.status} className="text-center p-4 rounded-lg bg-gray-50 border border-gray-200">
                        <p className={`text-2xl font-bold ${s.status === 'published' ? 'text-green-600' : s.status === 'draft' ? 'text-yellow-600' : s.status === 'approved' ? 'text-blue-600' : 'text-gray-500'}`}>
                          {s.count}
                        </p>
                        <p className="text-sm text-gray-500 capitalize">{s.status}</p>
                      </div>
                    ))}
                  </div>
                  <p className="text-sm text-gray-400">Total schedules: <span className="font-semibold text-gray-700">{totalSchedules}</span></p>
                </div>

                {/* Quick Stats — each card opens the tab that lists the records
                    behind the number. A count that leads nowhere makes the data
                    behind it look missing, which is exactly how the faculty
                    roster (now on the Faculty Load tab) came across. */}
                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                  {[
                    {
                      tab: 'faculty' as Tab,
                      icon: '👨‍🏫',
                      label: 'Faculty Members',
                      value: new Set(facultyWorkload.map((f) => f.faculty_id)).size,
                      valueClass: 'text-purple-600',
                      detail: `${new Set(facultyWorkload.filter((f) => f.assigned_hours > 0).map((f) => f.faculty_id)).size} with active load`,
                      cta: 'View members and subjects',
                    },
                    {
                      tab: 'rooms' as Tab,
                      icon: '🏫',
                      label: 'Rooms',
                      value: rooms.length,
                      valueClass: 'text-blue-600',
                      detail: `${rooms.filter((r) => r.type === 'lecture').length} lecture, ${rooms.filter((r) => r.type === 'computer_lab').length} labs`,
                      cta: 'View room usage',
                    },
                    {
                      tab: 'sections' as Tab,
                      icon: '📋',
                      label: 'Sections',
                      value: sectionSummary.length,
                      valueClass: 'text-teal-600',
                      detail: `${sectionSummary.reduce((sum, s) => sum + s.total_sessions, 0)} total sessions`,
                      cta: 'View section summary',
                    },
                  ].map((stat) => (
                    <button
                      key={stat.label}
                      type="button"
                      onClick={() => setActiveTab(stat.tab)}
                      className="rounded-lg border border-gray-200 bg-white p-6 text-left shadow-md transition hover:border-[#0a2f9c] hover:shadow-lg"
                    >
                      <h3 className="text-sm font-medium text-gray-500 mb-1">{stat.icon} {stat.label}</h3>
                      <p className={`text-3xl font-bold ${stat.valueClass}`}>{stat.value}</p>
                      <p className="text-xs text-gray-400 mt-1">{stat.detail}</p>
                      <p className="mt-3 text-xs font-semibold text-[#0a2f9c]">{stat.cta} →</p>
                    </button>
                  ))}
                </div>
              </div>
            )}

            {/* ========== FACULTY WORKLOAD TAB ========== */}
            {activeTab === 'faculty' && (
              <div className="bg-white rounded-lg shadow-md p-6">
                <h2 className="text-lg font-semibold text-gray-800 mb-4">Faculty Teaching Load</h2>
                <p className="text-sm text-gray-500 mb-4">Assigned hours vs. maximum load per faculty and academic term (published schedules only)</p>
                {/* A roster whose every figure is zero means nothing has been
                    published yet — say so instead of leaving the reader to
                    interpret sixteen "No load" badges. */}
                {facultyWorkload.length > 0 && facultyWorkload.every((f) => f.assigned_hours === 0) && (
                  <p className="mb-4 rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    No published schedules yet — assigned hours appear here once a schedule is published.
                  </p>
                )}
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="bg-gray-800 text-white">
                        <th className="p-3 text-left">Name</th>
                        <th className="p-3 text-left">Type</th>
                        <th className="p-3 text-left">Academic Year</th>
                        <th className="p-3 text-left">Semester</th>
                        <th className="p-3 text-left">Subjects</th>
                        <th className="p-3 text-center">Assigned Hours</th>
                        <th className="p-3 text-center">Max Load</th>
                        <th className="p-3 text-center">Utilization</th>
                        <th className="p-3 text-left">Load Bar</th>
                        <th className="p-3 text-center">Schedule</th>
                      </tr>
                    </thead>
                    <tbody>
                      {facultyWorkload.map((f) => {
                        const pct = f.utilization_percent ?? 0
                        const barColor = pct > 90 ? 'bg-red-500' : pct > 70 ? 'bg-yellow-500' : 'bg-green-500'
                        const rowKey = `${f.faculty_id}-${f.academic_year ?? 'none'}-${f.semester_name ?? 'none'}`
                        return (
                          <tr key={rowKey} className="border-t border-gray-200 hover:bg-gray-50">
                            <td className="p-3 font-medium">{f.name}</td>
                            <td className="p-3 capitalize">{f.faculty_type.replace('_', ' ')}</td>
                            <td className="p-3 whitespace-nowrap">{f.academic_year ?? '—'}</td>
                            <td className="p-3 whitespace-nowrap">{f.semester_name ?? '—'}</td>
                            <td className="p-3">{f.subjects?.join(', ') || '—'}</td>
                            <td className="p-3 text-center font-semibold">{f.assigned_hours}h</td>
                            <td className="p-3 text-center">{f.max_teaching_load}h</td>
                            <td className="p-3 text-center">
                              <span className={`px-2 py-0.5 rounded text-xs font-medium ${
                                pct > 90 ? 'bg-red-100 text-red-700' :
                                pct > 70 ? 'bg-yellow-100 text-yellow-700' :
                                'bg-green-100 text-green-700'
                              }`}>
                                {f.assigned_hours === 0 ? 'No load' : f.utilization_percent === null ? 'N/A' : `${pct}%`}
                              </span>
                            </td>
                            <td className="p-3">
                              <div className="w-full bg-gray-200 rounded-full h-2.5">
                                <div className={`${barColor} h-2.5 rounded-full`} style={{ width: `${Math.min(pct, 100)}%` }} />
                              </div>
                            </td>
                            <td className="p-3 text-center">
                              {/* Opens in a new tab, matching the dashboard's
                                  Print link: printing is a side trip, and the
                                  reports table should still be here when the
                                  admin closes the printed document. */}
                              <a
                                href={`/print-faculty-schedule?faculty=${f.faculty_id}`}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-block bg-blue-600 text-white px-3 py-1 rounded text-xs hover:bg-blue-700 transition whitespace-nowrap"
                              >
                                🖨 Printable
                              </a>
                            </td>
                          </tr>
                        )
                      })}
                      {facultyWorkload.length === 0 && (
                        <tr><td colSpan={10} className="p-4 text-center text-gray-400">No faculty data</td></tr>
                      )}
                    </tbody>
                  </table>
                </div>
              </div>
            )}

            {/* ========== ROOM UTILIZATION TAB ========== */}
            {activeTab === 'rooms' && (
              <div className="bg-white rounded-lg shadow-md p-6">
                <h2 className="text-lg font-semibold text-gray-800 mb-4">Room Utilization</h2>
                <p className="text-sm text-gray-500 mb-4">Booked hours per week per room (published schedules only)</p>
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="bg-gray-800 text-white">
                        <th className="p-3 text-left">Room Name</th>
                        <th className="p-3 text-left">Type</th>
                        <th className="p-3 text-center">Capacity</th>
                        <th className="p-3 text-center">Booked Hours/Week</th>
                        <th className="p-3 text-left">Usage</th>
                      </tr>
                    </thead>
                    <tbody>
                      {rooms.sort((a, b) => b.booked_hours_per_week - a.booked_hours_per_week).map((r) => (
                        <tr key={r.room_id} className="border-t border-gray-200 hover:bg-gray-50">
                          <td className="p-3 font-medium">{r.name}</td>
                          <td className="p-3 capitalize">{r.type === 'computer_lab' ? 'Computer Lab' : 'Lecture'}</td>
                          <td className="p-3 text-center">{r.capacity}</td>
                          <td className="p-3 text-center font-semibold">{r.booked_hours_per_week}h</td>
                          <td className="p-3">
                            <div className="w-full bg-gray-200 rounded-full h-2.5">
                              <div
                                className={`h-2.5 rounded-full ${r.booked_hours_per_week > 30 ? 'bg-blue-600' : r.booked_hours_per_week > 15 ? 'bg-blue-400' : 'bg-blue-200'}`}
                                style={{ width: `${Math.min((r.booked_hours_per_week / 40) * 100, 100)}%` }}
                              />
                            </div>
                          </td>
                        </tr>
                      ))}
                      {rooms.length === 0 && (
                        <tr><td colSpan={5} className="p-4 text-center text-gray-400">No room data</td></tr>
                      )}
                    </tbody>
                  </table>
                </div>
              </div>
            )}

            {/* ========== SECTION SUMMARY TAB ========== */}
            {activeTab === 'sections' && (
              <div className="bg-white rounded-lg shadow-md p-6">
                <h2 className="text-lg font-semibold text-gray-800 mb-4">Section Summary</h2>
                <p className="text-sm text-gray-500 mb-4">Sessions, hours, and faculty count per section (published schedules)</p>
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="bg-gray-800 text-white">
                        <th className="p-3 text-left">Section</th>
                        <th className="p-3 text-center">Year</th>
                        <th className="p-3 text-center">Semester</th>
                        <th className="p-3 text-center">Sessions</th>
                        <th className="p-3 text-center">Total Hours</th>
                        <th className="p-3 text-center">Faculty</th>
                        <th className="p-3 text-center">Subjects</th>
                      </tr>
                    </thead>
                    <tbody>
                      {sectionSummary.map((s) => (
                        <tr key={s.section_id} className="border-t border-gray-200 hover:bg-gray-50">
                          <td className="p-3 font-medium">{s.name}</td>
                          <td className="p-3 text-center">{s.year_level}</td>
                          <td className="p-3 text-center">{s.semester_name}</td>
                          <td className="p-3 text-center">{s.total_sessions}</td>
                          <td className="p-3 text-center font-semibold">{s.total_hours}h</td>
                          <td className="p-3 text-center">{s.faculty_count}</td>
                          <td className="p-3 text-center">{s.subjects_count}</td>
                        </tr>
                      ))}
                      {sectionSummary.length === 0 && (
                        <tr><td colSpan={7} className="p-4 text-center text-gray-400">No section data</td></tr>
                      )}
                    </tbody>
                  </table>
                </div>
              </div>
            )}

            {/* ========== CONFLICTS / LOGS TAB ========== */}
            {activeTab === 'conflicts' && (
              <div className="bg-white rounded-lg shadow-md p-6">
                <div className="flex items-start justify-between gap-4 mb-4">
                  <div>
                    <h2 className="text-lg font-semibold text-gray-800">Schedule Generation Logs</h2>
                    <p className="text-sm text-gray-500">History of all AI schedule generation attempts</p>
                  </div>
                  {conflicts.length > 0 && (
                    <button
                      type="button"
                      onClick={clearGenerationLogs}
                      className="shrink-0 rounded-md border border-red-200 bg-red-50 px-3 py-1.5 text-xs font-medium text-red-700 transition hover:bg-red-100"
                    >
                      🗑 Clear history
                    </button>
                  )}
                </div>
                {conflicts.length === 0 && (
                  <p className="text-gray-400 text-sm">No generation logs found.</p>
                )}
                <div className="space-y-3">
                  {conflicts.map((log) => (
                    <div key={log.id} className="border border-gray-200 rounded-lg p-4">
                      <div className="flex justify-between items-center mb-2">
                        <div className="flex items-center gap-2">
                          <span className="font-semibold text-gray-800">Section: {log.section}</span>
                          <span className={`px-2 py-0.5 rounded text-xs font-medium ${statusColor(log.status)}`}>
                            {log.status.toUpperCase()}
                          </span>
                        </div>
                        <span className="text-xs text-gray-400">
                          {new Date(log.created_at).toLocaleString()}
                        </span>
                      </div>
                      {log.message && (
                        <p className="text-sm text-gray-600 mb-2">{log.message}</p>
                      )}
                      {log.unscheduled_sessions && Array.isArray(log.unscheduled_sessions) && log.unscheduled_sessions.length > 0 && (
                        <div className="bg-yellow-50 border border-yellow-200 rounded p-3 mt-2">
                          <p className="text-xs font-medium text-yellow-700 mb-2">
                            Unscheduled sessions ({log.unscheduled_sessions.length})
                          </p>
                          <ul className="space-y-2">
                            {log.unscheduled_sessions.map((u, i) => {
                              if (typeof u === 'string') {
                                return <li key={i} className="text-xs text-yellow-800">{u}</li>
                              }
                              const label = u?.subject_code
                                ?? (u?.subject_id != null ? `Subject #${u.subject_id}` : 'Unknown subject')
                              const type = u?.session_type
                                ? u.session_type.charAt(0).toUpperCase() + u.session_type.slice(1)
                                : 'Session'
                              return (
                                <li key={i} className="text-xs leading-relaxed text-yellow-800">
                                  <span className="font-semibold">{label}</span>
                                  {u?.subject_title && <span className="text-yellow-700"> — {u.subject_title}</span>}
                                  <span className="ml-1 rounded bg-yellow-100 px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wide text-yellow-700">
                                    {type}
                                  </span>
                                  <span className="mt-0.5 block">{u?.reason ?? 'No reason recorded.'}</span>
                                </li>
                              )
                            })}
                          </ul>
                          <button
                            type="button"
                            onClick={() => setRawOpen((prev) => ({ ...prev, [log.id]: !prev[log.id] }))}
                            className="mt-3 text-[11px] font-medium text-yellow-800 underline underline-offset-2 hover:text-yellow-900"
                          >
                            {rawOpen[log.id] ? 'Hide full details' : 'View full details'}
                          </button>
                          {rawOpen[log.id] && (
                            <pre className="mt-2 max-h-64 overflow-auto whitespace-pre-wrap break-words rounded border border-yellow-200 bg-white/70 p-2 text-[11px] leading-relaxed text-yellow-900">
                              {JSON.stringify(log.unscheduled_sessions, null, 2)}
                            </pre>
                          )}
                        </div>
                      )}
                      <p className="text-xs text-gray-400 mt-2">Requested by: {log.requested_by}</p>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </>
        )}
      </div>
    </div>
  )
}
