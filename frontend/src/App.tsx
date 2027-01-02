import { BrowserRouter, Routes, Route, Navigate } from 'react-router-dom'
import { useAuth } from './context/auth'
import { AuthProvider } from './context/AuthProvider'
import TermsAcceptanceGate from './components/TermsAcceptanceGate'
import LoginPage from './pages/LoginPage'
import PrivacyPolicyPage from './pages/PrivacyPolicyPage'
import TermsOfUsePage from './pages/TermsOfUsePage'
import AdminDashboard from './pages/AdminDashboard'
import PrintableSchedule from './pages/PrintableSchedule'
import PrintableFacultySchedule from './pages/PrintableFacultySchedule'
import MfaEnrollPage from './pages/MfaEnrollPage'
import MfaSettingsPage from './pages/MfaSettingsPage'
import RoomsPage from './pages/admin/RoomsPage'
import UsersPage from './pages/admin/UsersPage'
import FacultyPage from './pages/admin/FacultyPage'
import SubjectsPage from './pages/admin/SubjectsPage'
import SectionsPage from './pages/admin/SectionsPage'
import ReportsPage from './pages/admin/ReportsPage'
import ScheduleSessionEditor from './pages/admin/ScheduleSessionEditor'

/*
 * Routing is driven by the session state, not by the presence of a token.
 *
 * An administrator who has not enrolled MFA holds a restricted token: the
 * server accepts it only for the MFA endpoints and answers 403 everywhere else.
 * So the guard sends that account to /mfa/enroll — before the Terms of Use
 * prompt and before any business page — rather than letting it load a dashboard
 * it cannot use.
 *
 * None of this is the security boundary. `EnsureUserIsAdmin` refuses business
 * routes server-side; these guards only stop the UI from presenting a page that
 * would fail.
 */

function LoadingScreen() {
  return (
    <div className="min-h-screen bg-slate-100 px-6 py-24">
      <p role="status" className="mx-auto max-w-md text-center text-sm text-slate-600">
        Checking your session…
      </p>
    </div>
  )
}

function Dashboard() {
  return <AdminDashboard />
}

function ProtectedRoute({
  children,
  requireTerms = true,
}: {
  children: React.ReactNode
  requireTerms?: boolean
}) {
  const { status } = useAuth()

  if (status === 'authResolving') return <LoadingScreen />
  if (status === 'restricted') return <Navigate to="/mfa/enroll" replace />
  if (status !== 'authenticated') return <Navigate to="/login" replace />

  if (!requireTerms) return <>{children}</>
  return <TermsAcceptanceGate>{children}</TermsAcceptanceGate>
}

function EnrollRoute({ children }: { children: React.ReactNode }) {
  const { status } = useAuth()

  if (status === 'authResolving') return <LoadingScreen />
  // An enrolled account has nothing to enrol: the server would answer 422.
  if (status === 'authenticated') return <Navigate to="/dashboard" replace />
  if (status !== 'restricted') return <Navigate to="/login" replace />

  return <>{children}</>
}

function SettingsRoute({ children }: { children: React.ReactNode }) {
  const { status } = useAuth()

  if (status === 'authResolving') return <LoadingScreen />
  if (status === 'restricted') return <Navigate to="/mfa/enroll" replace />
  if (status !== 'authenticated') return <Navigate to="/login" replace />

  return <>{children}</>
}

function AppRoutes() {
  const { status } = useAuth()
  const signedIn = status === 'authenticated'
  const needsEnrollment = status === 'restricted'

  return (
    <Routes>
      <Route
        path="/login"
        element={
          status === 'authResolving' ? (
            <LoadingScreen />
          ) : signedIn ? (
            <Navigate to="/dashboard" replace />
          ) : needsEnrollment ? (
            <Navigate to="/mfa/enroll" replace />
          ) : (
            <LoginPage />
          )
        }
      />
      {/* Public: the policies have to be readable before signing in, and they
          hold no data from the system. Declared as real routes so a direct
          visit or a browser refresh lands on the document itself. */}
      <Route path="/privacy" element={<PrivacyPolicyPage />} />
      <Route path="/terms" element={<TermsOfUsePage />} />

      {/* Reachable while restricted, and outside the Terms gate: enrolment has
          to be possible before anything else is asked of the account. */}
      <Route path="/mfa/enroll" element={<EnrollRoute><MfaEnrollPage /></EnrollRoute>} />
      <Route path="/mfa/settings" element={<SettingsRoute><MfaSettingsPage /></SettingsRoute>} />

      <Route path="/dashboard" element={<ProtectedRoute><Dashboard /></ProtectedRoute>} />
      <Route path="/admin/rooms" element={<ProtectedRoute><RoomsPage /></ProtectedRoute>} />
      <Route path="/admin/users" element={<ProtectedRoute><UsersPage /></ProtectedRoute>} />
      <Route path="/admin/faculty" element={<ProtectedRoute><FacultyPage /></ProtectedRoute>} />
      <Route path="/admin/subjects" element={<ProtectedRoute><SubjectsPage /></ProtectedRoute>} />
      <Route path="/admin/sections" element={<ProtectedRoute><SectionsPage /></ProtectedRoute>} />
      <Route path="/admin/reports" element={<ProtectedRoute><ReportsPage /></ProtectedRoute>} />
      <Route path="/admin/schedules/:scheduleId/sessions" element={<ProtectedRoute><ScheduleSessionEditor /></ProtectedRoute>} />
      <Route path="/print-schedule" element={<ProtectedRoute requireTerms={false}><PrintableSchedule /></ProtectedRoute>} />
      <Route path="/print-faculty-schedule" element={<ProtectedRoute requireTerms={false}><PrintableFacultySchedule /></ProtectedRoute>} />
      <Route
        path="*"
        element={
          <Navigate
            to={signedIn ? '/dashboard' : needsEnrollment ? '/mfa/enroll' : '/login'}
            replace
          />
        }
      />
    </Routes>
  )
}

function App() {
  return (
    <BrowserRouter>
      <AuthProvider>
        <AppRoutes />
      </AuthProvider>
    </BrowserRouter>
  )
}

export default App
