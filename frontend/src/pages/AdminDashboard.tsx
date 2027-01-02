import { useEffect, useState, useCallback, useMemo, useRef } from 'react'
import { NavLink } from 'react-router-dom'
import { useAuth, API_BASE_URL, apiFetch } from '../context/auth'
import { formatTimeRange } from '../utils/time'
import { SYSTEM_NAME, SYSTEM_ORG } from '../constants/system'
import DashboardFooter from '../components/DashboardFooter'
import SectionFilterCombobox from '../components/SectionFilterCombobox'
import {
  buildSectionCatalogMap,
  filterReviewSchedules,
  getDepartmentOptions,
  getSectionFilterOptions,
  getYearLevelOptions,
  resolveScheduleSection,
  resolveSectionDepartmentCode,
  sanitizeSelectedSectionId,
  type DepartmentMeta,
} from '../utils/scheduleReviewFilters'
import './AdminDashboard.css'

type Faculty = {
  id: number
  name: string
  faculty_type: string
  max_teaching_load: number
  subjects?: { code: string; title: string }[]
}

type Section = {
  id: number
  name: string
  year_level: number
  academic_year?: string
  semester_name: string
  department_id?: number | null
  department?: DepartmentMeta | null
  subjects?: { code: string }[]
}

type Room = {
  id: number
  name: string
  type: string
}

type Session = {
  id: number
  subject?: { code: string }
  faculty?: { id: number; name: string }
  room?: { id: number; name: string }
  session_type?: string
  day_of_week: number
  start_time: string
  end_time: string
}

type Schedule = {
  id: number
  section_id: number
  status: 'draft' | 'approved' | 'published' | 'archived'
  generated_at: string
  section?: {
    id: number
    name: string
    year_level: number
    academic_year?: string
    semester_name: string
    department_id?: number | null
    department?: DepartmentMeta | null
  }
  sessions?: Session[]
}

const ALL_DAYS = [
  { val: 1, label: 'Monday' }, { val: 2, label: 'Tuesday' }, { val: 3, label: 'Wednesday' },
  { val: 4, label: 'Thursday' }, { val: 5, label: 'Friday' }, { val: 6, label: 'Saturday' },
  { val: 7, label: 'Sunday' },
]

export default function AdminDashboard() {
  const { user, token, logout } = useAuth()
  const [faculties, setFaculties] = useState<Faculty[]>([])
  const [rooms, setRooms] = useState<Room[]>([])
  const [sections, setSections] = useState<Section[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [generating, setGenerating] = useState(false)
  const [generateResult, setGenerateResult] = useState('')
  const [selectedSectionId, setSelectedSectionId] = useState<number | null>(null)
  const [showArchived, setShowArchived] = useState(false)
  const [selectedAcademicYear, setSelectedAcademicYear] = useState('')
  const [selectedSemester, setSelectedSemester] = useState('')
  const [selectedStatus, setSelectedStatus] = useState('')
  const [selectedYearLevel, setSelectedYearLevel] = useState('')
  const [selectedDepartmentId, setSelectedDepartmentId] = useState('')
  const [selectedReviewSectionId, setSelectedReviewSectionId] = useState('')

  const [schedules, setSchedules] = useState<Schedule[]>([])
  const [schedulesLoading, setSchedulesLoading] = useState(false)

  const [editingSession, setEditingSession] = useState<Session | null>(null)
  const [editDay, setEditDay] = useState(1)
  const [editStart, setEditStart] = useState('')
  const [editEnd, setEditEnd] = useState('')
  const [editRoomId, setEditRoomId] = useState<number | null>(null)
  const [editFacultyId, setEditFacultyId] = useState<number | null>(null)
  const [editError, setEditError] = useState('')
  const [editSaving, setEditSaving] = useState(false)

  const [showDeleteConfirm, setShowDeleteConfirm] = useState(false)
  const [deleteTargetId, setDeleteTargetId] = useState<number | null>(null)

  // UI-only mobile/tablet navigation drawer state and focus refs
  const [mobileNavOpen, setMobileNavOpen] = useState(false)
  const menuButtonRef = useRef<HTMLButtonElement | null>(null)
  const closeDrawerButtonRef = useRef<HTMLButtonElement | null>(null)

  const headers = useCallback(function headers() {
    return {
      Authorization: `Bearer ${token}`,
      'Accept': 'application/json',
      'Content-Type': 'application/json',
    }
  }, [token])

  const fetchSchedules = useCallback(async () => {
    setSchedulesLoading(true)
    try {
      let url = `${API_BASE_URL}/schedules?show_archived=${showArchived}`
      if (selectedAcademicYear) {
        url += `&academic_year=${selectedAcademicYear}`
      }
      if (selectedSemester) {
        url += `&semester_name=${selectedSemester}`
      }
      if (selectedStatus) {
        url += `&status=${selectedStatus}`
      }
      const response = await apiFetch(url, { headers: headers() })
      if (response.ok) {
        const data = await response.json()
        setSchedules(Array.isArray(data) ? data : [])
      }
    } catch { /* ignore */ } finally {
      setSchedulesLoading(false)
    }
  }, [showArchived, selectedAcademicYear, selectedSemester, selectedStatus, headers])

  useEffect(() => {
    void Promise.resolve().then(() => {
      fetchSchedules()
    })
  }, [showArchived, selectedAcademicYear, selectedSemester, selectedStatus, fetchSchedules])

  useEffect(() => {
    async function fetchData() {
      try {
        const [facRes, secRes, roomRes] = await Promise.all([
          apiFetch(`${API_BASE_URL}/faculties`, { headers: headers() }),
          apiFetch(`${API_BASE_URL}/sections`, { headers: headers() }),
          apiFetch(`${API_BASE_URL}/rooms`, { headers: headers() }),
        ])
        if (facRes.ok) {
          const data = await facRes.json()
          setFaculties(Array.isArray(data) ? data : [])
        }
        if (secRes.ok) {
          const data = await secRes.json()
          setSections(Array.isArray(data) ? data : [])
          // If no section is selected yet, select the first section once the data arrives.
          // The functional update form is a state updater, not a direct effect-side setState.
          setSelectedSectionId(prev => prev ?? (Array.isArray(data) ? data[0]?.id : null))
        }
        if (roomRes.ok) {
          const data = await roomRes.json()
          setRooms(Array.isArray(data) ? data : [])
        }
      } catch (err) {
        setError(err instanceof Error ? err.message : 'Something went wrong')
      } finally {
        // The roster and the section/room pickers are populated above; the
        // panel must leave its loading state whether the batch succeeded or
        // failed, otherwise it reads "Loading..." for the rest of the session.
        setLoading(false)
      }
    }

    // Kick off the initial data fetches after a microtask, so no synchronous
    // setState happens during the effect body (which would trigger the
    // set-state-in-effect warning and a possible double render).
    void Promise.resolve().then(() => {
      fetchData()
      fetchSchedules()
    })
  }, [token, headers, fetchSchedules])

  async function handleGenerate() {
    if (!selectedSectionId) return

    // Warn before replacing work that already exists for this section, so a
    // misclick does not archive the current draft without the admin noticing.
    const existing = schedules.filter(
      (s) => s.section_id === selectedSectionId && s.status !== 'archived'
    )
    if (existing.length > 0) {
      const published = existing.find((s) => s.status === 'published')
      const approved = existing.find((s) => s.status === 'approved')
      const draft = existing.find((s) => s.status === 'draft')
      const has = [
        published && `a published schedule (#${published.id})`,
        approved && `an approved schedule (#${approved.id})`,
        draft && `a generated draft (#${draft.id})`,
      ].filter(Boolean).join(' and ')
      const effect = published
        ? 'Generating archives any current draft and creates a new one; the published timetable stays live until you publish the new schedule.'
        : 'Generating archives the existing schedule and creates a new draft.'
      if (!confirm(`This section already has ${has}. ${effect}\n\nGenerate anyway?`)) return
    }

    setGenerating(true)
    setGenerateResult('')
    try {
      const response = await apiFetch(`${API_BASE_URL}/schedules/generate/${selectedSectionId}`, {
        method: 'POST', headers: headers(),
      })
      const data = await response.json()
      if (!response.ok) throw new Error(data.message || data.error || 'Generation failed')
      setGenerateResult(`✅ Status: ${data.status} — ${data.sessions?.length ?? 0} sessions created.`)
      fetchSchedules()
    } catch (err) {
      setGenerateResult(err instanceof Error ? `❌ Error: ${err.message}` : 'Something went wrong')
    } finally {
      setGenerating(false)
    }
  }

  async function handleApprove(scheduleId: number) {
    try {
      const response = await apiFetch(`${API_BASE_URL}/schedules/${scheduleId}/approve`, {
        method: 'PATCH', headers: headers(),
      })
      const data = await response.json()
      if (!response.ok) throw new Error(data.message || 'Approval failed')
      fetchSchedules()
    } catch (err) {
      alert(err instanceof Error ? err.message : 'Approval failed')
    }
  }

  async function handlePublish(scheduleId: number) {
    try {
      const response = await apiFetch(`${API_BASE_URL}/schedules/${scheduleId}/publish`, {
        method: 'PATCH', headers: headers(),
      })
      const data = await response.json()
      if (!response.ok) throw new Error(data.message || 'Publish failed')
      fetchSchedules()
    } catch (err) {
      alert(err instanceof Error ? err.message : 'Publish failed')
    }
  }

  // 👇 NEW: Unpublish handler
  async function handleUnpublish(scheduleId: number) {
    if (!confirm('Unpublish this schedule? It will revert to draft for editing.')) return
    try {
      const response = await apiFetch(`${API_BASE_URL}/schedules/${scheduleId}/unpublish`, {
        method: 'PATCH', headers: headers(),
      })
      const data = await response.json()
      if (!response.ok) throw new Error(data.message || 'Unpublish failed')
      fetchSchedules()
    } catch (err) {
      alert(err instanceof Error ? err.message : 'Unpublish failed')
    }
  }

  function handleDeleteSchedule(scheduleId: number) {
    setDeleteTargetId(scheduleId)
    setShowDeleteConfirm(true)
  }

  async function confirmDelete() {
    if (!deleteTargetId) return
    try {
      const response = await apiFetch(`${API_BASE_URL}/schedules/${deleteTargetId}`, {
        method: 'DELETE', headers: headers(),
      })
      if (!response.ok) {
        const data = await response.json()
        throw new Error(data.message || 'Delete failed')
      }
      setShowDeleteConfirm(false)
      setDeleteTargetId(null)
      fetchSchedules()
    } catch (err) {
      alert(err instanceof Error ? err.message : 'Delete failed')
      setShowDeleteConfirm(false)
    }
  }

  function startEditSession(session: Session) {
    setEditingSession(session)
    setEditDay(session.day_of_week)
    setEditStart(session.start_time.substring(0, 5))
    setEditEnd(session.end_time.substring(0, 5))
    setEditRoomId(session.room?.id ?? null)
    setEditFacultyId(session.faculty?.id ?? null)
    setEditError('')
  }

  async function saveEditSession() {
    if (!editingSession) return
    setEditSaving(true)
    setEditError('')
    try {
      const response = await apiFetch(`${API_BASE_URL}/schedules/sessions/${editingSession.id}`, {
        method: 'PUT',
        headers: headers(),
        body: JSON.stringify({
          day_of_week: editDay,
          start_time: editStart.split(' ')[0],
          end_time: editEnd.split(' ')[0],
          room_id: editRoomId,
          faculty_id: editFacultyId,
        }),
      })
      const data = await response.json()
      if (!response.ok) {
        // The API always returns a generic `message` alongside a specific
        // `conflicts` list, so prefer the reasons — that is the actionable part.
        const details = Array.isArray(data.conflicts) && data.conflicts.length > 0
          ? data.conflicts.join(' ')
          : data.message
        throw new Error(details || 'Edit failed')
      }
      setEditingSession(null)
      fetchSchedules()
    } catch (err) {
      setEditError(err instanceof Error ? err.message : 'Something went wrong')
    } finally {
      setEditSaving(false)
    }
  }



  const yearLevelOptions = useMemo(() => getYearLevelOptions(sections), [sections])
  const departmentOptions = useMemo(() => getDepartmentOptions(sections), [sections])
  const sectionFilterOptions = useMemo(
    () =>
      getSectionFilterOptions(sections, {
        academicYear: selectedAcademicYear,
        semester: selectedSemester,
        yearLevel: selectedYearLevel,
        departmentId: selectedDepartmentId,
      }),
    [sections, selectedAcademicYear, selectedSemester, selectedYearLevel, selectedDepartmentId],
  )

  const filteredSchedules = useMemo(
    () =>
      filterReviewSchedules(schedules, sections, {
        academicYear: selectedAcademicYear,
        semester: selectedSemester,
        status: selectedStatus,
        showArchived,
        yearLevel: selectedYearLevel,
        departmentId: selectedDepartmentId,
        sectionId: selectedReviewSectionId,
      }),
    [
      schedules,
      sections,
      selectedAcademicYear,
      selectedSemester,
      selectedStatus,
      showArchived,
      selectedYearLevel,
      selectedDepartmentId,
      selectedReviewSectionId,
    ],
  )

  const hasActiveReviewFilters = Boolean(
    selectedAcademicYear ||
    selectedYearLevel ||
    selectedDepartmentId ||
    selectedSemester ||
    selectedReviewSectionId ||
    selectedStatus,
  )

  function handleAcademicYearFilterChange(nextAcademicYear: string) {
    setSelectedAcademicYear(nextAcademicYear)
    const nextOptions = getSectionFilterOptions(sections, {
      academicYear: nextAcademicYear,
      semester: selectedSemester,
      yearLevel: selectedYearLevel,
      departmentId: selectedDepartmentId,
    })
    setSelectedReviewSectionId((prev) => sanitizeSelectedSectionId(prev, nextOptions))
  }

  function handleSemesterFilterChange(nextSemester: string) {
    setSelectedSemester(nextSemester)
    const nextOptions = getSectionFilterOptions(sections, {
      academicYear: selectedAcademicYear,
      semester: nextSemester,
      yearLevel: selectedYearLevel,
      departmentId: selectedDepartmentId,
    })
    setSelectedReviewSectionId((prev) => sanitizeSelectedSectionId(prev, nextOptions))
  }

  function handleYearLevelFilterChange(nextYearLevel: string) {
    setSelectedYearLevel(nextYearLevel)
    const nextOptions = getSectionFilterOptions(sections, {
      academicYear: selectedAcademicYear,
      semester: selectedSemester,
      yearLevel: nextYearLevel,
      departmentId: selectedDepartmentId,
    })
    setSelectedReviewSectionId((prev) => sanitizeSelectedSectionId(prev, nextOptions))
  }

  function handleDepartmentFilterChange(nextDepartmentId: string) {
    setSelectedDepartmentId(nextDepartmentId)
    const nextOptions = getSectionFilterOptions(sections, {
      academicYear: selectedAcademicYear,
      semester: selectedSemester,
      yearLevel: selectedYearLevel,
      departmentId: nextDepartmentId,
    })
    setSelectedReviewSectionId((prev) => sanitizeSelectedSectionId(prev, nextOptions))
  }

  function handleResetReviewFilters() {
    setSelectedAcademicYear('')
    setSelectedYearLevel('')
    setSelectedDepartmentId('')
    setSelectedSemester('')
    setSelectedReviewSectionId('')
    setSelectedStatus('')
  }

  const selectedSection = sections.find((s) => s.id === selectedSectionId)
  // Headline numbers for the faculty summary. The full roster lives on the
  // Faculty page and the load analysis in Reports, so the dashboard only needs
  // the counts and a way to reach them.
  const fullTimeCount = faculties.filter((f) => f.faculty_type === 'full_time').length
  const partTimeCount = faculties.filter((f) => f.faculty_type === 'part_time').length

  // Pure read-only UI derivations from existing fetched state (never hardcoded).
  const sectionCatalogMap = useMemo(() => buildSectionCatalogMap(sections), [sections])

  const scheduleSummary = useMemo(() => {
    let published = 0
    let draft = 0
    let approved = 0
    let archived = 0
    let totalSessions = 0
    let publishedSessions = 0

    for (const schedule of schedules) {
      const sessionCount = schedule.sessions?.length ?? 0
      totalSessions += sessionCount
      if (schedule.status === 'published') {
        published += 1
        publishedSessions += sessionCount
      } else if (schedule.status === 'draft') {
        draft += 1
      } else if (schedule.status === 'approved') {
        approved += 1
      } else if (schedule.status === 'archived') {
        archived += 1
      }
    }

    return {
      total: schedules.length,
      published,
      draft,
      approved,
      archived,
      totalSessions,
      publishedSessions,
      otherSessions: totalSessions - publishedSessions,
    }
  }, [schedules])

  // Pure UI-only Escape key, focus handling, and body scroll lock for the mobile navigation drawer.
  useEffect(() => {
    if (!mobileNavOpen) return
    const previousOverflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    const frame = requestAnimationFrame(() => {
      closeDrawerButtonRef.current?.focus()
    })
    function handleDrawerKeyDown(event: KeyboardEvent) {
      if (event.key === 'Escape') {
        setMobileNavOpen(false)
        requestAnimationFrame(() => {
          menuButtonRef.current?.focus()
        })
      }
    }
    window.addEventListener('keydown', handleDrawerKeyDown)
    return () => {
      cancelAnimationFrame(frame)
      window.removeEventListener('keydown', handleDrawerKeyDown)
      document.body.style.overflow = previousOverflow
    }
  }, [mobileNavOpen])

  const userInitials = useMemo(() => {
    const raw = (user?.name ?? '').trim()
    if (!raw) return 'AD'
    const parts = raw.split(/\s+/).filter(Boolean)
    return parts.slice(0, 2).map((p) => p[0]?.toUpperCase() ?? '').join('') || 'AD'
  }, [user?.name])

  const sidebarGroups = [
    {
      label: 'Workspace',
      items: [
        {
          to: '/dashboard',
          label: 'Dashboard',
          end: true,
          icon: (
            <svg className="h-4.5 w-4.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.9} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <rect x="3" y="3" width="7" height="7" rx="1.5" />
              <rect x="14" y="3" width="7" height="7" rx="1.5" />
              <rect x="14" y="14" width="7" height="7" rx="1.5" />
              <rect x="3" y="14" width="7" height="7" rx="1.5" />
            </svg>
          ),
        },
      ],
    },
    {
      label: 'Administration',
      items: [
        {
          to: '/admin/users',
          label: 'Users',
          end: false,
          icon: (
            <svg className="h-4.5 w-4.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.9} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
              <circle cx="9" cy="7" r="4" />
              <path d="M22 21v-2a4 4 0 0 0-3-3.87" />
              <path d="M16 3.13a4 4 0 0 1 0 7.75" />
            </svg>
          ),
        },
        {
          to: '/admin/faculty',
          label: 'Faculty',
          end: false,
          icon: (
            <svg className="h-4.5 w-4.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.9} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <path d="M22 10v6M2 10l10-5 10 5-10 5z" />
              <path d="M6 12v5c3 3 9 3 12 0v-5" />
            </svg>
          ),
        },
        {
          to: '/admin/subjects',
          label: 'Subjects',
          end: false,
          icon: (
            <svg className="h-4.5 w-4.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.9} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20" />
              <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z" />
              <line x1="9" y1="7" x2="15" y2="7" />
              <line x1="9" y1="11" x2="16" y2="11" />
            </svg>
          ),
        },
        {
          to: '/admin/rooms',
          label: 'Rooms',
          end: false,
          icon: (
            <svg className="h-4.5 w-4.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.9} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <rect x="3" y="4" width="18" height="12" rx="2" />
              <path d="M8 20h8" />
              <path d="M12 16v4" />
            </svg>
          ),
        },
        {
          to: '/admin/sections',
          label: 'Sections',
          end: false,
          icon: (
            <svg className="h-4.5 w-4.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.9} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" />
              <polyline points="9 22 9 12 15 12 15 22" />
            </svg>
          ),
        },
      ],
    },
    {
      label: 'Analytics',
      items: [
        {
          to: '/admin/reports',
          label: 'Reports',
          end: false,
          icon: (
            <svg className="h-4.5 w-4.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.9} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <line x1="18" y1="20" x2="18" y2="10" />
              <line x1="12" y1="20" x2="12" y2="4" />
              <line x1="6" y1="20" x2="6" y2="14" />
            </svg>
          ),
        },
      ],
    },
    {
      label: 'Account',
      items: [
        {
          to: '/mfa/settings',
          label: 'Security',
          end: false,
          icon: (
            <svg className="h-4.5 w-4.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.9} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" />
            </svg>
          ),
        },
      ],
    },
  ]

  function closeMobileNav() {
    setMobileNavOpen(false)
    requestAnimationFrame(() => {
      menuButtonRef.current?.focus()
    })
  }

  function renderSidebarContent(isDrawer: boolean) {
    return (
      <>
        <div className="itfss-cc-sidebar-pattern" aria-hidden="true" />

        {/* Sidebar Header */}
        <div className="relative z-10 flex items-center justify-between gap-2 border-b border-white/10 px-4 py-4">
          <div className="flex min-w-0 items-center gap-3">
            <div className="itfss-cc-seal-frame shrink-0 rounded-lg p-1">
              <img
                src="/lcc-seal.png"
                alt="Lapu-Lapu City College seal"
                className="h-9 w-9 object-contain"
              />
            </div>
            <div className="min-w-0">
              <p className="truncate text-sm font-bold tracking-wide text-white">ITFSS</p>
              <p className="truncate text-[10px] font-semibold uppercase tracking-[0.08em] text-sky-200/90">
                College of Technology
              </p>
              <p className="truncate text-[10px] font-medium text-[#E8B644]">
                BIT / ELEC · {SYSTEM_ORG}
              </p>
            </div>
          </div>

          {isDrawer && (
            <button
              ref={closeDrawerButtonRef}
              type="button"
              onClick={closeMobileNav}
              aria-label="Close navigation menu"
              className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md border border-white/15 bg-white/5 text-slate-200 transition hover:bg-white/15 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#E8B644]"
            >
              <svg className="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                <line x1="18" y1="6" x2="6" y2="18" />
                <line x1="6" y1="6" x2="18" y2="18" />
              </svg>
            </button>
          )}
        </div>

        {/* Grouped Navigation Links */}
        <nav
          aria-label={isDrawer ? 'Mobile administration modules' : 'Primary administration modules'}
          className="relative z-10 min-h-0 flex-1 space-y-5 overflow-y-auto px-3 py-5"
        >
          {sidebarGroups.map((group) => (
            <div key={group.label}>
              <p className="itfss-cc-sidebar-section-label">{group.label}</p>
              <ul className="space-y-1">
                {group.items.map((item) => (
                  <li key={item.to}>
                    <NavLink
                      to={item.to}
                      end={item.end}
                      onClick={() => {
                        if (isDrawer) setMobileNavOpen(false)
                      }}
                      className={({ isActive }) =>
                        `itfss-cc-sidebar-link${isActive ? ' itfss-cc-sidebar-link-active' : ''}`
                      }
                    >
                      {item.icon}
                      <span className="truncate">{item.label}</span>
                    </NavLink>
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </nav>

        {/* Sidebar Footer: Authenticated User + Demo + Logout */}
        <div className="relative z-10 border-t border-white/10 px-4 py-4">
          <div className="mb-3 flex items-center gap-2.5">
            <span
              aria-hidden="true"
              className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-[#E8B644]/50 bg-[#1B3766] text-xs font-bold text-[#E8B644]"
            >
              {userInitials}
            </span>
            <div className="min-w-0 flex-1">
              <p className="truncate text-xs font-semibold text-white">
                {user?.name || 'Administrator'}
              </p>
              <span className="inline-flex items-center gap-1 text-[10px] font-semibold uppercase tracking-wider text-emerald-300">
                <span className="h-1.5 w-1.5 rounded-full bg-emerald-400" aria-hidden="true" />
                DEMO
              </span>
            </div>
          </div>

          <button
            type="button"
            onClick={logout}
            className="itfss-cc-sidebar-logout"
          >
            <svg className="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
              <polyline points="16 17 21 12 16 7" />
              <line x1="21" y1="12" x2="9" y2="12" />
            </svg>
            Log out
          </button>
        </div>
      </>
    )
  }

  return (
    <div className="itfss-command-center">
      <div className="itfss-cc-shell">
        {/* Desktop Permanent Fixed Left Sidebar */}
        <aside
          aria-label="Sidebar navigation"
          className="itfss-cc-sidebar itfss-cc-sidebar-desktop"
        >
          {renderSidebarContent(false)}
        </aside>

        {/* Mobile & Tablet Accessible Drawer */}
        {mobileNavOpen && (
          <div className="fixed inset-0 z-50 flex lg:hidden">
            <div
              className="itfss-cc-drawer-backdrop fixed inset-0"
              onClick={closeMobileNav}
              aria-hidden="true"
            />
            <div
              id="itfss-sidebar-drawer"
              role="dialog"
              aria-modal="true"
              aria-label="Navigation menu"
              className="itfss-cc-sidebar itfss-cc-sidebar-drawer z-10 flex w-[260px] max-w-[85vw] flex-col"
            >
              {renderSidebarContent(true)}
            </div>
          </div>
        )}

        {/* Main Workspace Column */}
        <div className="itfss-cc-main-column flex min-w-0 flex-1 flex-col">
          {/* Compact Sticky Topbar */}
          <header className="itfss-cc-topbar sticky top-0 z-20 flex h-14 items-center justify-between gap-3 px-4 sm:px-6 lg:px-8">
            <div className="flex min-w-0 items-center gap-3">
              <button
                ref={menuButtonRef}
                type="button"
                onClick={() => setMobileNavOpen(true)}
                aria-label="Open navigation menu"
                aria-expanded={mobileNavOpen}
                aria-controls="itfss-sidebar-drawer"
                className="itfss-cc-btn-focus inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-slate-200 bg-white text-[#10213F] transition hover:bg-slate-50 lg:hidden"
              >
                <svg className="h-4.5 w-4.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                  <line x1="3" y1="6" x2="21" y2="6" />
                  <line x1="3" y1="12" x2="21" y2="12" />
                  <line x1="3" y1="18" x2="21" y2="18" />
                </svg>
              </button>

              <nav aria-label="Breadcrumb" className="flex min-w-0 items-center gap-2 text-xs">
                <span className="font-semibold text-[#64748B]">ITFSS</span>
                <span aria-hidden="true" className="text-slate-300">/</span>
                <span className="truncate font-bold text-[#10213F]">Dashboard</span>
              </nav>

              <span className="hidden h-4 w-px bg-slate-200 sm:inline-block" aria-hidden="true" />
              <span className="hidden truncate text-[11px] font-medium text-[#64748B] sm:inline">
                College of Technology · BIT / ELEC
              </span>
            </div>

            <div className="flex shrink-0 items-center gap-2.5">
              <span className="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wider text-emerald-700">
                <span className="h-1.5 w-1.5 rounded-full bg-emerald-500" aria-hidden="true" />
                DEMO
              </span>
              <span className="hidden text-xs font-medium text-[#334155] sm:inline">
                {user?.name}
              </span>
              <button
                type="button"
                onClick={logout}
                className="itfss-cc-topbar-logout lg:hidden"
              >
                Log out
              </button>
            </div>
          </header>

          {/* Main Dashboard Content */}
          <main className="mx-auto w-full max-w-6xl flex-1 space-y-6 px-4 py-6 sm:px-6 lg:px-8">
            {/* Compact Welcome Heading */}
            <div className="flex flex-col gap-1 border-b border-slate-200/80 pb-4 sm:flex-row sm:items-end sm:justify-between">
              <div className="min-w-0">
                <p className="text-[11px] font-bold uppercase tracking-[0.12em] text-[#2563EB]">
                  {SYSTEM_ORG} · College of Technology
                </p>
                <h1 className="mt-1 text-2xl font-bold tracking-tight text-[#10213F]">
                  Technology Scheduling Center
                </h1>
                <p className="mt-0.5 text-sm text-[#64748B]">
                  Intelligent scheduling for faculty, classrooms, and laboratories.
                </p>
              </div>
              <p className="text-xs text-[#64748B] sm:text-right">
                Welcome back, <span className="font-semibold text-[#172033]">{user?.name}</span>
                <span className="block truncate text-[11px] text-slate-400" title={SYSTEM_NAME}>
                  BIT / ELEC Operations
                </span>
              </p>
            </div>

        {/* A failed initial load surfaces clearly at the top of the command center. */}
        {error && (
          <div
            role="alert"
            className="flex items-start gap-2.5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 shadow-xs"
          >
            <svg className="mt-0.5 h-4 w-4 shrink-0 text-red-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <circle cx="12" cy="12" r="10" />
              <line x1="12" y1="8" x2="12" y2="12" />
              <line x1="12" y1="16" x2="12.01" y2="16" />
            </svg>
            <span>{error}</span>
          </div>
        )}

        {/* KPI Overview Strip */}
        <section aria-label="Schedule overview metrics">
          <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
            <span className="itfss-cc-divider-tag">Operational Snapshot</span>
            <span className="text-[11px] font-medium text-[#64748B]">
              {schedulesLoading
                ? 'Refreshing metrics...'
                : showArchived
                  ? 'Including archived schedules in view'
                  : 'Active schedule inventory from live API'}
            </span>
          </div>

          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div className="itfss-cc-kpi p-5">
              <div className="itfss-cc-kpi-accent bg-[#2563EB]" aria-hidden="true" />
              <div className="flex items-start justify-between gap-3">
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                    Total Schedules
                  </p>
                  <p className="itfss-cc-kpi-value mt-2 text-3xl font-bold text-[#172033]">
                    {schedulesLoading ? '—' : scheduleSummary.total}
                  </p>
                </div>
                <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-blue-50 text-[#2563EB]">
                  <svg className="h-4.5 w-4.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                    <line x1="16" y1="2" x2="16" y2="6" />
                    <line x1="8" y1="2" x2="8" y2="6" />
                    <line x1="3" y1="10" x2="21" y2="10" />
                  </svg>
                </span>
              </div>
              <p className="mt-2.5 text-xs text-[#64748B]">
                {loading ? 'Loading sections...' : `${sections.length} section${sections.length === 1 ? '' : 's'} registered`}
                {showArchived && scheduleSummary.archived > 0 ? ` · ${scheduleSummary.archived} archived` : ''}
              </p>
            </div>

            <div className="itfss-cc-kpi p-5">
              <div className="itfss-cc-kpi-accent bg-emerald-600" aria-hidden="true" />
              <div className="flex items-start justify-between gap-3">
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                    Published Schedules
                  </p>
                  <p className="itfss-cc-kpi-value mt-2 text-3xl font-bold text-[#172033]">
                    {schedulesLoading ? '—' : scheduleSummary.published}
                  </p>
                </div>
                <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-emerald-50 text-emerald-700">
                  <svg className="h-4.5 w-4.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14" />
                    <polyline points="22 4 12 14.01 9 11.01" />
                  </svg>
                </span>
              </div>
              <p className="mt-2.5 text-xs text-[#64748B]">
                {schedulesLoading
                  ? 'Calculating...'
                  : `${scheduleSummary.publishedSessions} published session${scheduleSummary.publishedSessions === 1 ? '' : 's'}`}
              </p>
            </div>

            <div className="itfss-cc-kpi p-5">
              <div className="itfss-cc-kpi-accent bg-amber-500" aria-hidden="true" />
              <div className="flex items-start justify-between gap-3">
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                    Draft Schedules
                  </p>
                  <p className="itfss-cc-kpi-value mt-2 text-3xl font-bold text-[#172033]">
                    {schedulesLoading ? '—' : scheduleSummary.draft}
                  </p>
                </div>
                <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-amber-50 text-amber-700">
                  <svg className="h-4.5 w-4.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                    <path d="M12 20h9" />
                    <path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" />
                  </svg>
                </span>
              </div>
              <p className="mt-2.5 text-xs text-[#64748B]">
                {schedulesLoading
                  ? 'Calculating...'
                  : scheduleSummary.approved > 0
                    ? `${scheduleSummary.approved} approved · awaiting publish`
                    : 'Awaiting review & approval'}
              </p>
            </div>

            <div className="itfss-cc-kpi p-5">
              <div className="itfss-cc-kpi-accent bg-[#0F9D9A]" aria-hidden="true" />
              <div className="flex items-start justify-between gap-3">
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                    Total Sessions
                  </p>
                  <p className="itfss-cc-kpi-value mt-2 text-3xl font-bold text-[#172033]">
                    {schedulesLoading ? '—' : scheduleSummary.totalSessions}
                  </p>
                </div>
                <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-teal-50 text-[#0F9D9A]">
                  <svg className="h-4.5 w-4.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10" />
                    <polyline points="12 6 12 12 16 14" />
                  </svg>
                </span>
              </div>
              <p className="mt-2.5 text-xs text-[#64748B]">
                {schedulesLoading
                  ? 'Calculating...'
                  : `${scheduleSummary.publishedSessions} published · ${scheduleSummary.otherSessions} draft/other`}
              </p>
            </div>
          </div>
        </section>

        {/* Generate Schedule Panel */}
        <section className="itfss-cc-panel overflow-hidden" aria-labelledby="generate-schedule-heading">
          <div className="itfss-cc-panel-header-navy px-5 py-4 sm:px-6">
            <div className="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
              <div className="flex items-center gap-2.5">
                <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-white/10 text-[#E8B644]">
                  <svg className="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                    <polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2" />
                  </svg>
                </span>
                <div>
                  <h2 id="generate-schedule-heading" className="text-sm font-bold uppercase tracking-[0.09em] text-white">
                    Generate Schedule
                  </h2>
                  <p className="text-xs text-slate-200/85">
                    Produce a draft timetable for a section using the constraint-based scheduler.
                  </p>
                </div>
              </div>
              <span className="hidden rounded-full border border-sky-400/30 bg-sky-500/15 px-2.5 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-sky-200 sm:inline-flex">
                Constraint Solver Workflow
              </span>
            </div>
          </div>

          <div className="p-5 sm:p-6">
            <div className="flex flex-col gap-4 lg:flex-row lg:items-end">
              <div className="w-full lg:max-w-md">
                <label
                  htmlFor="generate-section"
                  className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[#10213F]"
                >
                  Target Section
                </label>
                <div className="relative">
                  <select
                    id="generate-section"
                    value={selectedSectionId ?? ''}
                    onChange={(e) => setSelectedSectionId(parseInt(e.target.value))}
                    className="itfss-cc-select w-full py-2.5 text-sm"
                  >
                    {sections.map((s) => (
                      <option key={s.id} value={s.id}>
                        {s.name} (Year {s.year_level} — {s.semester_name})
                      </option>
                    ))}
                  </select>
                  <svg
                    className="pointer-events-none absolute right-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400"
                    fill="none"
                    stroke="currentColor"
                    strokeWidth={2}
                    viewBox="0 0 24 24"
                    aria-hidden="true"
                  >
                    <path strokeLinecap="round" strokeLinejoin="round" d="M6 9l6 6 6-6" />
                  </svg>
                </div>
              </div>

              <button
                type="button"
                onClick={handleGenerate}
                disabled={generating || !selectedSectionId}
                className="itfss-cc-btn-focus inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-lg bg-[#2563EB] px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-[#1D4ED8] disabled:cursor-not-allowed disabled:opacity-45"
              >
                <svg className="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                  <polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2" />
                </svg>
                {generating ? 'Generating...' : `Generate Schedule for ${selectedSection?.name || '...'}`}
              </button>
            </div>

            {selectedSection && (
              <div className="mt-4 rounded-lg border border-slate-200 bg-[#F8FAFC] px-4 py-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span className="text-[11px] font-bold uppercase tracking-wider text-[#64748B]">
                    Assigned Subjects Preview
                  </span>
                  <span className="text-[11px] font-medium text-[#64748B]">
                    {selectedSection.subjects?.length ?? 0} subject{(selectedSection.subjects?.length ?? 0) === 1 ? '' : 's'}
                  </span>
                </div>
                {selectedSection.subjects && selectedSection.subjects.length > 0 ? (
                  <div className="mt-2 flex flex-wrap gap-1.5">
                    {selectedSection.subjects.map((s) => (
                      <span
                        key={s.code}
                        className="inline-flex items-center rounded-md border border-slate-200 bg-white px-2.5 py-0.5 font-mono text-[11px] font-semibold text-[#10213F]"
                      >
                        {s.code}
                      </span>
                    ))}
                  </div>
                ) : (
                  <p className="mt-1.5 text-xs text-[#64748B]">None assigned</p>
                )}
              </div>
            )}

            {generateResult && (
              <p
                role="status"
                className={`mt-4 rounded-lg border px-3.5 py-2.5 text-sm font-medium ${
                  generateResult.startsWith('\u274c')
                    ? 'border-red-200 bg-red-50 text-red-700'
                    : 'border-emerald-200 bg-emerald-50 text-emerald-800'
                }`}
              >
                {generateResult}
              </p>
            )}
          </div>
        </section>

        {/* Schedule Review & Approval Workspace */}
        <section className="itfss-cc-panel p-5 sm:p-6" aria-labelledby="schedule-review-heading">
          <div className="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
              <h2 id="schedule-review-heading" className="text-lg font-bold tracking-tight text-[#10213F]">
                Schedule Review &amp; Approval
              </h2>
              <p className="mt-0.5 text-xs text-[#64748B]">
                Filter by term, year level, program, section, or publication status to review timetables and sessions.
              </p>
            </div>
            <button
              type="button"
              onClick={() => setShowArchived(!showArchived)}
              className="itfss-cc-btn-focus inline-flex items-center justify-center gap-1.5 self-start rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-[#172033] transition hover:border-[#10213F] hover:bg-slate-50 sm:self-auto"
            >
              <svg className="h-3.5 w-3.5 text-[#64748B]" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                <polyline points="21 8 21 21 3 21 3 8" />
                <rect x="1" y="3" width="22" height="5" />
                <line x1="10" y1="12" x2="14" y2="12" />
              </svg>
              {showArchived ? 'Hide Archived' : 'Show Archived'}
            </button>
          </div>

          {/* Academic year / year level / program / semester / section / status filter bar */}
          <div className="itfss-cc-filter-bar mb-4 p-3.5">
            <div className="flex flex-wrap items-center gap-2.5" role="group" aria-label="Schedule filters">
              <div className="relative">
                <select
                  value={selectedAcademicYear}
                  onChange={(e) => handleAcademicYearFilterChange(e.target.value)}
                  className="itfss-cc-select"
                  aria-label="Academic year"
                >
                  <option value="">All years</option>
                  <option value="2026-2027">2026-2027</option>
                </select>
                <svg className="pointer-events-none absolute right-2 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" fill="none" stroke="currentColor" strokeWidth={2} viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" d="M6 9l6 6 6-6" /></svg>
              </div>
              <div className="relative">
                <select
                  value={selectedYearLevel}
                  onChange={(e) => handleYearLevelFilterChange(e.target.value)}
                  className="itfss-cc-select"
                  aria-label="Year level"
                >
                  <option value="">All year levels</option>
                  {yearLevelOptions.map((opt) => (
                    <option key={opt.value} value={opt.value}>{opt.label}</option>
                  ))}
                </select>
                <svg className="pointer-events-none absolute right-2 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" fill="none" stroke="currentColor" strokeWidth={2} viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" d="M6 9l6 6 6-6" /></svg>
              </div>
              <div className="relative">
                <select
                  value={selectedDepartmentId}
                  onChange={(e) => handleDepartmentFilterChange(e.target.value)}
                  className="itfss-cc-select"
                  aria-label="Program / Department"
                >
                  <option value="">All programs</option>
                  {departmentOptions.map((dept) => (
                    <option key={dept.value} value={dept.value}>{dept.code}</option>
                  ))}
                </select>
                <svg className="pointer-events-none absolute right-2 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" fill="none" stroke="currentColor" strokeWidth={2} viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" d="M6 9l6 6 6-6" /></svg>
              </div>
              <div className="relative">
                <select
                  value={selectedSemester}
                  onChange={(e) => handleSemesterFilterChange(e.target.value)}
                  className="itfss-cc-select"
                  aria-label="Semester"
                >
                  <option value="">All semesters</option>
                  <option value="1st Semester">1st Semester</option>
                  <option value="2nd Semester">2nd Semester</option>
                </select>
                <svg className="pointer-events-none absolute right-2 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" fill="none" stroke="currentColor" strokeWidth={2} viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" d="M6 9l6 6 6-6" /></svg>
              </div>
              <SectionFilterCombobox
                options={sectionFilterOptions}
                departments={departmentOptions}
                value={selectedReviewSectionId}
                onChange={setSelectedReviewSectionId}
                aria-label="Section"
              />
              <div className="relative">
                <select
                  value={selectedStatus}
                  onChange={(e) => setSelectedStatus(e.target.value)}
                  className="itfss-cc-select"
                  aria-label="Status"
                >
                  <option value="">All statuses</option>
                  <option value="draft">Draft</option>
                  <option value="approved">Approved</option>
                  <option value="published">Published</option>
                </select>
                <svg className="pointer-events-none absolute right-2 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" fill="none" stroke="currentColor" strokeWidth={2} viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" d="M6 9l6 6 6-6" /></svg>
              </div>
              {hasActiveReviewFilters && (
                <button
                  type="button"
                  onClick={handleResetReviewFilters}
                  className="itfss-cc-btn-focus rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-[#172033] transition hover:bg-slate-100"
                >
                  Reset filters
                </button>
              )}
            </div>
          </div>

          {!schedulesLoading && schedules.length > 0 && (
            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 text-xs text-[#64748B]">
              <p>
                Showing <span className="font-semibold text-[#172033]">{filteredSchedules.length}</span> of{' '}
                <span className="font-semibold text-[#172033]">{schedules.length}</span> schedule{schedules.length === 1 ? '' : 's'}
              </p>
              <div className="flex flex-wrap items-center gap-3 text-[11px]">
                <span className="inline-flex items-center gap-1.5">
                  <span className="h-2 w-2 rounded-full bg-[#2563EB]" aria-hidden="true" />
                  BIT
                </span>
                <span className="inline-flex items-center gap-1.5">
                  <span className="h-2 w-2 rounded-full bg-[#0F9D9A]" aria-hidden="true" />
                  ELEC
                </span>
                <span className="inline-flex items-center gap-1.5">
                  <span className="h-2 w-2 rounded-full bg-emerald-600" aria-hidden="true" />
                  Published
                </span>
                <span className="inline-flex items-center gap-1.5">
                  <span className="h-2 w-2 rounded-full bg-amber-500" aria-hidden="true" />
                  Draft
                </span>
              </div>
            </div>
          )}

          {schedulesLoading && (
            <div className="rounded-xl border border-dashed border-slate-300 bg-slate-50 px-4 py-10 text-center text-sm text-[#64748B]">
              Loading schedules...
            </div>
          )}
          {!schedulesLoading && schedules.length === 0 && (
            <div className="rounded-xl border border-dashed border-slate-300 bg-slate-50 px-4 py-10 text-center text-sm text-[#64748B]">
              No schedules found.
            </div>
          )}
          {!schedulesLoading && schedules.length > 0 && filteredSchedules.length === 0 && (
            <div className="rounded-xl border border-dashed border-slate-300 bg-slate-50 px-4 py-10 text-center text-sm text-[#64748B]">
              No schedules match the selected filters.
            </div>
          )}

          {!schedulesLoading && filteredSchedules.length > 0 && (
            <div className="space-y-4">
              {filteredSchedules.map((schedule) => {
                const resolvedSection = resolveScheduleSection(schedule, sectionCatalogMap)
                const deptCode = resolveSectionDepartmentCode(resolvedSection).toUpperCase()
                const isBit = deptCode === 'BIT'
                const isElec = deptCode === 'ELEC'
                const programAccentClass = isBit
                  ? 'itfss-cc-program-bit'
                  : isElec
                    ? 'itfss-cc-program-elec'
                    : 'itfss-cc-program-default'
                const sessionCount = schedule.sessions?.length ?? 0

                return (
                  <article key={schedule.id} className={`itfss-cc-card overflow-hidden ${programAccentClass}`}>
                    <div className="flex flex-col gap-3 px-4 py-3.5 sm:px-5 lg:flex-row lg:items-center lg:justify-between">
                      <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                          <span className="font-bold text-[#10213F]">
                            Schedule #{schedule.id}
                          </span>
                          {deptCode && (
                            <span
                              className={`inline-flex items-center rounded-md px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider ${
                                isBit
                                  ? 'bg-blue-50 text-[#1D4ED8] ring-1 ring-inset ring-blue-200'
                                  : isElec
                                    ? 'bg-teal-50 text-[#0F766E] ring-1 ring-inset ring-teal-200'
                                    : 'bg-slate-100 text-slate-700 ring-1 ring-inset ring-slate-200'
                              }`}
                            >
                              {deptCode}
                            </span>
                          )}
                          <span
                            className={`inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-semibold capitalize ${
                              schedule.status === 'published'
                                ? 'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-200'
                                : schedule.status === 'approved'
                                  ? 'bg-blue-50 text-blue-700 ring-1 ring-inset ring-blue-200'
                                  : schedule.status === 'archived'
                                    ? 'bg-slate-100 text-slate-600 ring-1 ring-inset ring-slate-200'
                                    : 'bg-amber-50 text-amber-800 ring-1 ring-inset ring-amber-200'
                            }`}
                          >
                            <span
                              className={`h-1.5 w-1.5 rounded-full ${
                                schedule.status === 'published'
                                  ? 'bg-emerald-600'
                                  : schedule.status === 'approved'
                                    ? 'bg-blue-600'
                                    : schedule.status === 'archived'
                                      ? 'bg-slate-400'
                                      : 'bg-amber-500'
                              }`}
                              aria-hidden="true"
                            />
                            {schedule.status}
                          </span>
                        </div>

                        <div className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-[#64748B]">
                          <span className="font-medium text-[#172033]">
                            {schedule.section
                              ? `${schedule.section.name} — Year ${schedule.section.year_level} (${schedule.section.semester_name})`
                              : `Section #${schedule.section_id}`}
                          </span>
                          <span aria-hidden="true" className="text-slate-300">•</span>
                          <span>
                            {sessionCount} session{sessionCount === 1 ? '' : 's'}
                          </span>
                        </div>
                      </div>

                      <div className="flex flex-wrap items-center gap-2 lg:shrink-0">
                        {/* The multi-session editor: split a subject across days, and the
                            required/scheduled/remaining hours the table below does not show.
                            A published schedule opens read-only. */}
                        {['draft', 'approved', 'published'].includes(schedule.status) && (
                          <a
                            href={`/admin/schedules/${schedule.id}/sessions`}
                            className="itfss-cc-btn-focus inline-flex items-center gap-1.5 rounded-lg bg-[#10213F] px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-[#142B52]"
                          >
                            <svg className="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                              <rect x="3" y="4" width="18" height="18" rx="2" />
                              <line x1="3" y1="10" x2="21" y2="10" />
                            </svg>
                            Sessions
                          </a>
                        )}
                        {schedule.status === 'draft' && (
                          <button
                            type="button"
                            onClick={() => handleApprove(schedule.id)}
                            className="itfss-cc-btn-focus inline-flex items-center gap-1.5 rounded-lg bg-[#2563EB] px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-[#1D4ED8]"
                          >
                            Approve
                          </button>
                        )}
                        {schedule.status === 'approved' && (
                          <button
                            type="button"
                            onClick={() => handlePublish(schedule.id)}
                            className="itfss-cc-btn-focus inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-emerald-700"
                          >
                            Publish
                          </button>
                        )}
                        {/* Published → Print/Download + Unpublish buttons */}
                        {schedule.status === 'published' && (
                          <>
                            <a
                              href={`/print-schedule?schedule=${schedule.id}`}
                              target="_blank"
                              rel="noreferrer"
                              className="itfss-cc-btn-focus inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-[#10213F] transition hover:border-[#2563EB] hover:bg-blue-50/60 hover:text-[#1D4ED8]"
                            >
                              <svg className="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                                <polyline points="6 9 6 2 18 2 18 9" />
                                <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" />
                                <rect x="6" y="14" width="12" height="8" />
                              </svg>
                              Print / PDF
                            </a>
                            <button
                              type="button"
                              onClick={() => handleUnpublish(schedule.id)}
                              className="itfss-cc-btn-focus inline-flex items-center gap-1.5 rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800 transition hover:bg-amber-100"
                            >
                              Unpublish
                            </button>
                          </>
                        )}
                        {/* Draft, approved and archived can all be discarded. Only a
                            published schedule is protected: it is the live timetable,
                            so it must be unpublished before it can be deleted. */}
                        {schedule.status !== 'published' && (
                          <button
                            type="button"
                            onClick={() => handleDeleteSchedule(schedule.id)}
                            className="itfss-cc-btn-focus inline-flex items-center gap-1 rounded-lg px-2.5 py-1.5 text-xs font-semibold text-red-600 transition hover:bg-red-50 hover:text-red-700"
                          >
                            <svg className="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                              <polyline points="3 6 5 6 21 6" />
                              <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" />
                              <path d="M10 11v6" />
                              <path d="M14 11v6" />
                            </svg>
                            Delete
                          </button>
                        )}
                      </div>
                    </div>

                    {schedule.sessions && schedule.sessions.length > 0 && (
                      <div className="itfss-cc-table-wrap">
                        <table className="itfss-cc-table">
                          <thead>
                            <tr>
                              <th>Subject</th>
                              <th>Type</th>
                              <th>Day</th>
                              <th>Time</th>
                              <th>Room</th>
                              <th>Faculty</th>
                              {(schedule.status === 'draft' || schedule.status === 'approved') && (
                                <th className="text-right">Actions</th>
                              )}
                            </tr>
                          </thead>
                          <tbody>
                            {schedule.sessions.map((session) => {
                              const isLab = session.session_type?.toLowerCase().includes('lab')
                              return (
                                <tr key={session.id}>
                                  <td className="font-mono text-xs font-semibold text-[#10213F]">
                                    {session.subject?.code ?? '—'}
                                  </td>
                                  <td>
                                    {session.session_type ? (
                                      <span
                                        className={`inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-medium capitalize ${
                                          isLab
                                            ? 'bg-teal-50 text-[#0F766E] ring-1 ring-inset ring-teal-200'
                                            : 'bg-slate-100 text-slate-700 ring-1 ring-inset ring-slate-200'
                                        }`}
                                      >
                                        {session.session_type}
                                      </span>
                                    ) : (
                                      '—'
                                    )}
                                  </td>
                                  <td className="whitespace-nowrap">{ALL_DAYS[session.day_of_week - 1]?.label ?? '—'}</td>
                                  <td className="whitespace-nowrap tabular-nums text-[#334155]">
                                    {formatTimeRange(session.start_time, session.end_time)}
                                  </td>
                                  <td className="whitespace-nowrap">{session.room?.name ?? '—'}</td>
                                  <td>{session.faculty?.name ?? '—'}</td>
                                  {(schedule.status === 'draft' || schedule.status === 'approved') && (
                                    <td className="text-right">
                                      <button
                                        type="button"
                                        onClick={() => startEditSession(session)}
                                        className="itfss-cc-btn-focus rounded px-2 py-1 text-xs font-semibold text-[#2563EB] transition hover:bg-blue-50 hover:text-[#1D4ED8]"
                                      >
                                        Edit
                                      </button>
                                    </td>
                                  )}
                                </tr>
                              )
                            })}
                          </tbody>
                        </table>
                      </div>
                    )}
                  </article>
                )
              })}
            </div>
          )}
        </section>

        {/* Session Edit Modal */}
        {editingSession && (
          <div className="fixed inset-0 z-50 flex items-center justify-center bg-[#10213F]/50 p-4 backdrop-blur-[1px]">
            <div className="w-full max-w-lg overflow-hidden rounded-xl border border-slate-200 bg-white shadow-2xl">
              <div className="border-b border-slate-200 bg-[#F8FAFC] px-6 py-4">
                <h3 className="text-base font-bold text-[#10213F]">
                  Edit Session: <span className="font-mono text-[#2563EB]">{editingSession.subject?.code ?? '—'}</span>
                </h3>
              </div>
              <div className="p-6">
                {editError && (
                  <div className="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">
                    ❌ {editError}
                  </div>
                )}
                <div className="mb-5 grid grid-cols-1 gap-4 sm:grid-cols-2">
                  <div>
                    <label className="mb-1 block text-xs font-semibold text-[#334155]">Day</label>
                    <select
                      value={editDay}
                      onChange={(e) => setEditDay(parseInt(e.target.value))}
                      className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-[#172033] focus:border-[#2563EB] focus:outline-none focus:ring-2 focus:ring-[#2563EB]/20"
                    >
                      {ALL_DAYS.map((d) => (
                        <option key={d.val} value={d.val}>{d.label}</option>
                      ))}
                    </select>
                  </div>
                  <div>
                    <label className="mb-1 block text-xs font-semibold text-[#334155]">Room</label>
                    <select
                      value={editRoomId ?? ''}
                      onChange={(e) => setEditRoomId(e.target.value ? parseInt(e.target.value) : null)}
                      className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-[#172033] focus:border-[#2563EB] focus:outline-none focus:ring-2 focus:ring-[#2563EB]/20"
                    >
                      <option value="">—</option>
                      {rooms.map((r) => (
                        <option key={r.id} value={r.id}>{r.name} ({r.type})</option>
                      ))}
                    </select>
                  </div>
                  <div>
                    <label className="mb-1 block text-xs font-semibold text-[#334155]">Start Time</label>
                    <input
                      type="time"
                      value={editStart}
                      onChange={(e) => setEditStart(e.target.value)}
                      className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-[#172033] focus:border-[#2563EB] focus:outline-none focus:ring-2 focus:ring-[#2563EB]/20"
                    />
                  </div>
                  <div>
                    <label className="mb-1 block text-xs font-semibold text-[#334155]">End Time</label>
                    <input
                      type="time"
                      value={editEnd}
                      onChange={(e) => setEditEnd(e.target.value)}
                      className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-[#172033] focus:border-[#2563EB] focus:outline-none focus:ring-2 focus:ring-[#2563EB]/20"
                    />
                  </div>
                  <div className="sm:col-span-2">
                    <label className="mb-1 block text-xs font-semibold text-[#334155]">Faculty</label>
                    <select
                      value={editFacultyId ?? ''}
                      onChange={(e) => setEditFacultyId(e.target.value ? parseInt(e.target.value) : null)}
                      className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-[#172033] focus:border-[#2563EB] focus:outline-none focus:ring-2 focus:ring-[#2563EB]/20"
                    >
                      <option value="">—</option>
                      {faculties.map((f) => (
                        <option key={f.id} value={f.id}>{f.name ?? `Faculty #${f.id}`}</option>
                      ))}
                    </select>
                  </div>
                </div>
                <div className="flex justify-end gap-2">
                  <button
                    type="button"
                    onClick={() => setEditingSession(null)}
                    className="itfss-cc-btn-focus rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-[#172033] transition hover:bg-slate-50"
                  >
                    Cancel
                  </button>
                  <button
                    type="button"
                    onClick={saveEditSession}
                    disabled={editSaving}
                    className="itfss-cc-btn-focus rounded-lg bg-[#2563EB] px-4 py-2 text-sm font-semibold text-white transition hover:bg-[#1D4ED8] disabled:opacity-50"
                  >
                    {editSaving ? 'Saving...' : 'Save Changes'}
                  </button>
                </div>
              </div>
            </div>
          </div>
        )}

        {/* Delete Confirmation Modal */}
        {showDeleteConfirm && (
          <div className="fixed inset-0 z-50 flex items-center justify-center bg-[#10213F]/50 p-4 backdrop-blur-[1px]">
            <div className="w-full max-w-sm rounded-xl border border-slate-200 bg-white p-6 shadow-2xl">
              <h3 className="text-base font-bold text-[#10213F]">Delete Schedule?</h3>
              <p className="mt-2 mb-6 text-sm text-[#64748B]">
                This will permanently delete this schedule and all its sessions. This cannot be undone.
              </p>
              <div className="flex justify-end gap-2">
                <button
                  type="button"
                  onClick={() => setShowDeleteConfirm(false)}
                  className="itfss-cc-btn-focus rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-[#172033] transition hover:bg-slate-50"
                >
                  Cancel
                </button>
                <button
                  type="button"
                  onClick={confirmDelete}
                  className="itfss-cc-btn-focus rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-red-700"
                >
                  Yes, Delete
                </button>
              </div>
            </div>
          </div>
        )}

        {/* Faculty summary strip — keeps the full-time/part-time split visible
            without duplicating the Faculty roster links above. */}
        <section className="itfss-cc-panel flex flex-col gap-2 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
          <div className="flex items-center gap-3">
            <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-[#EFF4FB] text-[#10213F]">
              <svg className="h-4.5 w-4.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.9} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                <path d="M22 10v6M2 10l10-5 10 5-10 5z" />
                <path d="M6 12v5c3 3 9 3 12 0v-5" />
              </svg>
            </span>
            <div>
              <p className="text-[11px] font-bold uppercase tracking-[0.1em] text-[#10213F]">Faculty Capacity Summary</p>
              <p className="text-sm text-[#475569]">
                {loading ? 'Loading...' : `${faculties.length} on record \u00b7 ${fullTimeCount} full-time \u00b7 ${partTimeCount} part-time`}
              </p>
            </div>
          </div>
          <span className="text-[11px] font-medium text-[#64748B]">
            Room records: {loading ? '—' : rooms.length}
          </span>
        </section>

        {/* College name and the policy links, in small type at the foot of the
            page: read occasionally, so they stay out of the way of the work
            without being hidden. */}
        <DashboardFooter />
          </main>
        </div>
      </div>
    </div>
  )
}
