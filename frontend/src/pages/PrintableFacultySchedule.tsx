import { useEffect, useState } from 'react'
import { useAuth, API_BASE_URL, apiFetch } from '../context/auth'
import { formatTime12h, formatTimeRange } from '../utils/time'
import PrintLetterhead from '../components/PrintLetterhead'
import {
  buildPrintableTermSections,
  getDayLabel,
  type PrintableSession,
  type TermSchedulePayload,
} from '../utils/facultySchedulePrint'

type FacultySchedule = {
  faculty: {
    id: number
    name: string
    faculty_type: string
    max_teaching_load: number
  }
  sessions: PrintableSession[]
  terms?: TermSchedulePayload[]
  total_hours: number
  hours_per_day: Record<string, number>
  distinct_sections: string[]
}

/**
 * One faculty member's published teaching schedule, laid out as a weekly grid.
 *
 * The grid is derived from the sessions themselves rather than a fixed
 * timetable, so a class on a Saturday or outside the usual hours still appears
 * instead of being silently dropped from the printout.
 *
 * Sessions are grouped by complete academic term (`academic_year` +
 * `semester_name`) so that sessions from different semesters are never combined
 * under one heading or compared against the 24-hour per-term maximum as a
 * cross-term total. Each represented term gets its own heading, sections list,
 * weekly grid, and Weekly Load Summary derived from the same session list.
 */
export default function PrintableFacultySchedule() {
  const { token } = useAuth()
  const [data, setData] = useState<FacultySchedule | null>(null)
  const [error, setError] = useState('')

  // ?faculty=ID — query param keeps this page linkable from the Reports tab.
  // Read during render: an address that names no faculty member is a property
  // of the request, not an external system to synchronize with, so the message
  // is derived below rather than written into state by an effect.
  const facultyId = new URLSearchParams(window.location.search).get('faculty')

  useEffect(() => {
    if (!facultyId) return

    apiFetch(`${API_BASE_URL}/reports/faculty/${facultyId}/schedule`, {
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
    })
      .then((r) => {
        if (!r.ok) throw new Error('Failed to load the faculty schedule')
        return r.json()
      })
      .then(setData)
      .catch((e) => setError(e instanceof Error ? e.message : 'Failed to load the faculty schedule'))
  }, [facultyId, token])

  if (!facultyId) {
    return (
      <div className="p-8 text-red-600">
        No faculty member specified.
        <a href="/admin/reports" className="text-blue-600 underline ml-2">Back to Reports</a>
      </div>
    )
  }

  if (error) {
    return (
      <div className="p-8 text-red-600">
        {error}
        <a href="/admin/reports" className="text-blue-600 underline ml-2">Back to Reports</a>
      </div>
    )
  }
  if (!data) {
    return <div className="p-8 text-gray-500">Loading schedule...</div>
  }

  const termSections = buildPrintableTermSections(
    data.sessions,
    data.faculty.max_teaching_load,
    data.terms,
  )

  return (
    <div className="print-area bg-white min-h-screen p-6">
      {/* Screen-only controls — hidden when printing */}
      <div className="no-print flex gap-3 justify-end mb-4 max-w-5xl mx-auto">
        <button onClick={() => window.print()}
          className="bg-blue-600 text-white px-4 py-2 rounded-md hover:bg-blue-700 transition">
          🖨 Print / Save as PDF
        </button>
        <a href="/admin/reports"
          className="btn-navy-outline">
          ← Back to Reports
        </a>
      </div>

      {/* Header — the school letterhead, then the document title.
          Per-term workload and section totals are shown inside each term
          section below rather than as a combined cross-term figure. */}
      <PrintLetterhead
        title="Faculty Teaching Schedule"
        subtitle={data.faculty.name}
      >
        <p className="text-center text-xs text-gray-600 capitalize">
          {data.faculty.faculty_type.replace('_', ' ')}
          {' · '}Maximum Load: {data.faculty.max_teaching_load}h per term
        </p>
        {termSections.length > 0 && (
          <p className="text-center text-xs text-gray-600">
            {termSections.length === 1
              ? '1 academic term represented'
              : `${termSections.length} academic terms represented`}
          </p>
        )}
      </PrintLetterhead>

      {termSections.length === 0 ? (
        <p className="max-w-5xl mx-auto text-center text-gray-500 py-12">
          No published sessions are assigned to {data.faculty.name} yet.
          A schedule must be published before it can be handed out.
        </p>
      ) : (
        <>
          {termSections.map((ts) => (
            <section key={ts.key} className="term-section max-w-5xl mx-auto mb-8">
              {/* Term header */}
              <div className="mb-4 border-b border-gray-300 pb-2">
                <h2 className="text-base font-bold text-gray-900 mb-1">
                  {ts.heading}
                </h2>
                <p className="text-xs text-gray-600">
                  Sections: {ts.distinct_sections.join(', ')}
                </p>
                <p className="text-xs text-gray-700 font-medium">
                  Assigned Load: {ts.assigned_hours}h of {ts.max_teaching_load}h
                  {ts.utilization_percent !== null ? ` (${ts.utilization_percent}%)` : ''}
                </p>
              </div>

              {/* Weekly grid */}
              <table className="schedule-grid w-full border-collapse text-[11px]">
                <thead>
                  <tr>
                    <th className="border border-gray-400 bg-gray-100 p-1 w-20">Time</th>
                    {ts.days.map((d) => (
                      <th key={d} className="border border-gray-400 bg-gray-100 p-1">
                        {getDayLabel(d)}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody>
                  {ts.slots.map((slot) => (
                    <tr key={slot}>
                      <td className="border border-gray-400 p-1 text-center font-medium">
                        {formatTime12h(slot)}
                      </td>
                      {ts.days.map((d) => {
                        const cell = ts.grid.get(`${d}-${slot}`) ?? []
                        return (
                          <td key={d} className="border border-gray-400 p-1 align-top">
                            {cell.map((s) => (
                              <div key={s.id} className="session-cell mb-0.5">
                                <span className="font-semibold">{s.subject_code}</span>
                                <span className="text-gray-600">
                                  {' '}({s.session_type === 'laboratory' ? 'Lab' : 'Lec'})
                                </span>
                                <br />
                                <span>{s.section}</span>
                                <br />
                                <span className="text-gray-600">
                                  {s.room} · {formatTimeRange(s.start_time, s.end_time)}
                                </span>
                              </div>
                            ))}
                          </td>
                        )
                      })}
                    </tr>
                  ))}
                </tbody>
              </table>

              {/* Flat list — derived from the exact same term session list as the
                  grid above so day, subject, section, room, time, and hours match. */}
              <div className="term-summary mt-4">
                <h3 className="text-sm font-semibold mb-2">
                  Weekly Load Summary — {ts.heading}
                </h3>
                <table className="w-full text-xs border-collapse">
                  <thead>
                    <tr className="bg-gray-100">
                      <th className="border border-gray-300 p-1 text-left">Day</th>
                      <th className="border border-gray-300 p-1 text-left">Subject</th>
                      <th className="border border-gray-300 p-1 text-left">Section</th>
                      <th className="border border-gray-300 p-1 text-left">Room</th>
                      <th className="border border-gray-300 p-1 text-left">Time</th>
                      <th className="border border-gray-300 p-1 text-right">Hours</th>
                    </tr>
                  </thead>
                  <tbody>
                    {ts.sessions.map((s) => (
                      <tr key={s.id}>
                        <td className="border border-gray-300 p-1">{getDayLabel(s.day_of_week)}</td>
                        <td className="border border-gray-300 p-1">{s.subject_code}</td>
                        <td className="border border-gray-300 p-1">{s.section}</td>
                        <td className="border border-gray-300 p-1">{s.room}</td>
                        <td className="border border-gray-300 p-1">
                          {formatTimeRange(s.start_time, s.end_time)}
                        </td>
                        <td className="border border-gray-300 p-1 text-right">{s.hours}</td>
                      </tr>
                    ))}
                    <tr className="bg-gray-100 font-semibold">
                      <td className="border border-gray-300 p-1" colSpan={5}>
                        Term Assigned Load (Max {ts.max_teaching_load}h
                        {ts.utilization_percent !== null ? ` · ${ts.utilization_percent}%` : ''})
                      </td>
                      <td className="border border-gray-300 p-1 text-right">{ts.assigned_hours}h</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </section>
          ))}
        </>
      )}

      <style>{`
        @media print {
          @page { size: A4 landscape; margin: 12mm; }
          .no-print { display: none !important; }
          body { background: white !important; }
          .schedule-grid { width: 100% !important; font-size: 10px; }
          .session-cell { break-inside: avoid; }
          .term-section + .term-section { break-before: page; page-break-before: always; }
          .term-summary { break-inside: avoid; }
        }
      `}</style>
    </div>
  )
}