import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { useAuth, API_BASE_URL, apiFetch } from '../../context/auth'
import PasswordConfirmDialog from '../../components/PasswordConfirmDialog'

type User = {
  id: number
  name: string
  email: string
  role: string
}

/*
 * The user-management actions that write credential state. The backend requires
 * the acting administrator's own `current_password` for all three, so each is
 * staged here and only sent once the confirmation dialog collects it.
 */
type PendingAction =
  | { kind: 'create' }
  | { kind: 'password'; id: number; label: string }
  | { kind: 'delete'; id: number; label: string }

type ErrorPayload = {
  message?: string
  errors?: Record<string, string[]>
}

/** The first server validation message for each field, in one line. */
function fieldErrors(errors: ErrorPayload['errors'], skip?: string): string {
  if (!errors) return ''
  return Object.entries(errors)
    .filter(([field]) => field !== skip)
    .map(([, messages]) => messages[0])
    .filter(Boolean)
    .join(' ')
}

async function readErrorPayload(response: Response): Promise<ErrorPayload> {
  try {
    return (await response.json()) as ErrorPayload
  } catch {
    return {}
  }
}

export default function UsersPage() {
  const { token } = useAuth()
  const [users, setUsers] = useState<User[]>([])
  const [loading, setLoading] = useState(true)
  const [form, setForm] = useState({ name: '', email: '', password: '', role: 'admin' })
  const [editing, setEditing] = useState<number | null>(null)
  const [error, setError] = useState('')
  const [pendingAction, setPendingAction] = useState<PendingAction | null>(null)
  const [dialogError, setDialogError] = useState('')
  const [dialogPasswordError, setDialogPasswordError] = useState('')
  const [busy, setBusy] = useState(false)

  const authHeaders: Record<string, string> = {
    Authorization: `Bearer ${token}`,
    'Content-Type': 'application/json',
  }

  async function fetchUsers() {
    setLoading(true)
    try {
      const res = await apiFetch(`${API_BASE_URL}/users`, {
        headers: { Authorization: `Bearer ${token}` },
      })
      const data = await res.json()
      setUsers(Array.isArray(data) ? data : [])
    } catch {
      setError('Failed to load users')
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    let cancelled = false

    ;(async () => {
      try {
        const res = await apiFetch(`${API_BASE_URL}/users`, {
          headers: { Authorization: `Bearer ${token}` },
        })
        const data = await res.json()
        if (!cancelled) setUsers(Array.isArray(data) ? data : [])
      } catch {
        if (!cancelled) setError('Failed to load users')
      } finally {
        if (!cancelled) setLoading(false)
      }
    })()

    return () => {
      cancelled = true
    }
  }, [token])

  function resetForm() {
    setForm({ name: '', email: '', password: '', role: 'admin' })
    setEditing(null)
  }

  function openDialog(action: PendingAction) {
    setError('')
    setDialogError('')
    setDialogPasswordError('')
    setPendingAction(action)
  }

  function closeDialog() {
    if (busy) return
    setPendingAction(null)
    setDialogError('')
    setDialogPasswordError('')
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    setError('')

    // A creation and any request that changes a password are reauthenticated
    // server-side; a name/email/role edit on its own is not, so it keeps its
    // original direct-save behaviour.
    if (editing === null) {
      openDialog({ kind: 'create' })
      return
    }

    if (form.password !== '') {
      openDialog({ kind: 'password', id: editing, label: form.email })
      return
    }

    const res = await apiFetch(`${API_BASE_URL}/users/${editing}`, {
      method: 'PUT',
      headers: authHeaders,
      body: JSON.stringify({ name: form.name, email: form.email, role: form.role }),
    })

    if (res.ok) {
      resetForm()
      fetchUsers()
      return
    }

    const data = await readErrorPayload(res)
    setError(fieldErrors(data.errors) || data.message || 'Failed to save user')
  }

  /** The confirmed request. Never retried automatically after a failure. */
  async function performPendingAction(currentPassword: string) {
    const action = pendingAction
    if (!action) return

    setBusy(true)
    setDialogError('')
    setDialogPasswordError('')

    try {
      let res: Response

      if (action.kind === 'delete') {
        res = await apiFetch(`${API_BASE_URL}/users/${action.id}`, {
          method: 'DELETE',
          headers: authHeaders,
          body: JSON.stringify({ current_password: currentPassword }),
        })
      } else {
        const body: Record<string, string> = {
          name: form.name,
          email: form.email,
          role: form.role,
          current_password: currentPassword,
        }
        if (form.password) body.password = form.password

        const url = action.kind === 'create' ? `${API_BASE_URL}/users` : `${API_BASE_URL}/users/${action.id}`
        const method = action.kind === 'create' ? 'POST' : 'PUT'

        res = await apiFetch(url, {
          method,
          headers: authHeaders,
          body: JSON.stringify(body),
        })
      }

      if (res.ok) {
        setPendingAction(null)
        setDialogError('')
        setDialogPasswordError('')
        resetForm()
        fetchUsers()
        return
      }

      const data = await readErrorPayload(res)

      if (res.status === 429) {
        setDialogError(data.message || 'Too many failed password confirmations. Please try again later.')
        return
      }

      const passwordMessages = data.errors?.current_password
      if (Array.isArray(passwordMessages) && passwordMessages.length > 0) {
        setDialogPasswordError(passwordMessages[0])
        return
      }

      setDialogError(fieldErrors(data.errors) || data.message || 'Failed to save user')
    } catch {
      setDialogError('Failed to save user')
    } finally {
      setBusy(false)
    }
  }

  function handleEdit(user: User) {
    setEditing(user.id)
    setForm({ name: user.name, email: user.email, password: '', role: user.role })
  }

  function handleDelete(user: User) {
    openDialog({ kind: 'delete', id: user.id, label: user.email })
  }

  function handleCancel() {
    resetForm()
  }

  const dialogTitle = pendingAction?.kind === 'create'
    ? 'Confirm user creation'
    : pendingAction?.kind === 'password'
      ? 'Confirm password change'
      : 'Confirm account deletion'

  const dialogDescription = pendingAction?.kind === 'create'
    ? 'Creating an administrator account requires your own current password.'
    : pendingAction?.kind === 'password'
      ? `Changing the password for ${pendingAction.label} signs that account out everywhere and cancels any pending sign-in challenges.`
      : pendingAction?.kind === 'delete'
        ? `Deleting ${pendingAction.label} removes the account and its credentials permanently.`
        : ''

  const dialogConfirmLabel = pendingAction?.kind === 'create'
    ? 'Create user'
    : pendingAction?.kind === 'password'
      ? 'Change password'
      : 'Delete account'

  return (
    <div className="min-h-screen bg-gray-100 p-8">
      <div className="max-w-4xl mx-auto">
        <div className="flex justify-between items-center mb-6">
          <h1 className="text-2xl font-bold text-gray-800">Users Management</h1>
          <Link to="/dashboard" className="btn-navy-outline">â† Back to Dashboard</Link>
        </div>

        {/* Form */}
        <div className="bg-white rounded-lg shadow-md p-6 mb-6">
          <h2 className="text-lg font-semibold mb-4">{editing ? 'Edit User' : 'Create User'}</h2>
          <p className="text-gray-500 text-sm mb-3">
            Admin accounts only â€” faculty are records managed under Faculty Management and do not log in.
          </p>
          {error && <p className="text-red-600 text-sm mb-3">{error}</p>}
          <form onSubmit={handleSubmit} className="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
              <label className="block text-sm font-medium text-gray-700 mb-1">Name</label>
              <input
                value={form.name}
                onChange={(e) => setForm({ ...form, name: e.target.value })}
                required
                className="w-full border border-gray-300 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500"
              />
            </div>
            <div>
              <label className="block text-sm font-medium text-gray-700 mb-1">Email</label>
              <input
                type="email"
                value={form.email}
                onChange={(e) => setForm({ ...form, email: e.target.value })}
                required
                className="w-full border border-gray-300 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500"
              />
            </div>
            <div>
              <label className="block text-sm font-medium text-gray-700 mb-1">Password {editing && '(leave blank to keep)'}</label>
              <input
                type="password"
                value={form.password}
                onChange={(e) => setForm({ ...form, password: e.target.value })}
                required={!editing}
                minLength={12}
                className="w-full border border-gray-300 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500"
              />
            </div>
            <div>
              <label className="block text-sm font-medium text-gray-700 mb-1">Role</label>
              <select
                value={form.role}
                onChange={(e) => setForm({ ...form, role: e.target.value })}
                className="w-full border border-gray-300 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500"
              >
                <option value="admin">Admin (Department Head)</option>
              </select>
            </div>
            <div className="flex gap-2 items-end">
              <button type="submit" className="bg-green-600 text-white px-4 py-2 rounded-md hover:bg-green-700 transition">
                {editing ? 'Update' : 'Create'}
              </button>
              {editing && (
                <button type="button" onClick={handleCancel} className="bg-gray-400 text-white px-4 py-2 rounded-md hover:bg-gray-500 transition">
                  Cancel
                </button>
              )}
            </div>
          </form>
        </div>

        {/* Table */}
        <div className="bg-white rounded-lg shadow-md overflow-hidden">
          <h2 className="text-lg font-semibold text-gray-800 p-4 border-b border-gray-200">All Users</h2>
          {loading && <p className="text-gray-500 p-4">Loading...</p>}
          {!loading && (
            <table className="w-full text-left">
              <thead className="bg-gray-800 text-white">
                <tr>
                  <th className="p-3">ID</th>
                  <th className="p-3">Name</th>
                  <th className="p-3">Email</th>
                  <th className="p-3">Role</th>
                  <th className="p-3">Actions</th>
                </tr>
              </thead>
              <tbody>
                {users.map((u) => (
                  <tr key={u.id} className="border-t border-gray-200">
                    <td className="p-3">{u.id}</td>
                    <td className="p-3">{u.name}</td>
                    <td className="p-3">{u.email}</td>
                    <td className="p-3 capitalize">{u.role}</td>
                    <td className="p-3">
                      <button onClick={() => handleEdit(u)} className="text-blue-600 hover:underline text-sm mr-3">Edit</button>
                      <button onClick={() => handleDelete(u)} className="text-red-600 hover:underline text-sm">Delete</button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>
      </div>

      <PasswordConfirmDialog
        open={pendingAction !== null}
        title={dialogTitle}
        description={dialogDescription}
        confirmLabel={dialogConfirmLabel}
        busy={busy}
        error={dialogError}
        passwordError={dialogPasswordError}
        onCancel={closeDialog}
        onSubmit={performPendingAction}
      />
    </div>
  )
}
