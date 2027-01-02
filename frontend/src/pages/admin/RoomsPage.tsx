import { useCallback, useEffect, useRef, useState } from 'react'
import { useAuth, API_BASE_URL, apiFetch } from '../../context/auth'
import { Link } from 'react-router-dom'
import { ROOM_TYPES } from '../../constants/roomTypes'

type Room = {
  id: number
  name: string
  type: string
  capacity: number
  status: string
}

const emptyForm = { name: '', type: 'lecture', capacity: 30, status: 'available' }
const UNLOADED = Symbol('unloaded')

async function requestRooms(authToken: string | null, signal: AbortSignal): Promise<Room[]> {
  const response = await apiFetch(`${API_BASE_URL}/rooms`, {
    headers: { Authorization: `Bearer ${authToken}` },
    signal,
  })
  if (!response.ok) throw new Error('Failed to load rooms')
  return (await response.json()) as Room[]
}

export default function RoomsPage() {
  const { token } = useAuth()
  const [rooms, setRooms] = useState<Room[]>([])
  const [loading, setLoading] = useState(true)
  const [loadedToken, setLoadedToken] = useState<string | null | typeof UNLOADED>(UNLOADED)
  const [error, setError] = useState('')
  const [form, setForm] = useState(emptyForm)
  const [editingId, setEditingId] = useState<number | null>(null)
  const [saving, setSaving] = useState(false)
  const requestIdRef = useRef(0)
  const abortControllerRef = useRef<AbortController | null>(null)

  const isLoading = loading || loadedToken !== token

  const fetchRooms = useCallback(async () => {
    abortControllerRef.current?.abort()
    const controller = new AbortController()
    abortControllerRef.current = controller
    const requestId = ++requestIdRef.current

    setLoading(true)
    try {
      const data = await requestRooms(token, controller.signal)
      if (controller.signal.aborted || requestIdRef.current !== requestId) return
      setRooms(data)
      setError('')
    } catch (err) {
      if (controller.signal.aborted || requestIdRef.current !== requestId) return
      setError(err instanceof Error ? err.message : 'Something went wrong')
    } finally {
      if (!controller.signal.aborted && requestIdRef.current === requestId) {
        if (abortControllerRef.current === controller) {
          abortControllerRef.current = null
        }
        setLoadedToken(token)
        setLoading(false)
      }
    }
  }, [token])

  useEffect(() => {
    abortControllerRef.current?.abort()
    const controller = new AbortController()
    abortControllerRef.current = controller
    const requestId = ++requestIdRef.current

    async function loadRooms() {
      try {
        const data = await requestRooms(token, controller.signal)
        if (controller.signal.aborted || requestIdRef.current !== requestId) return
        setRooms(data)
        setError('')
      } catch (err) {
        if (controller.signal.aborted || requestIdRef.current !== requestId) return
        setError(err instanceof Error ? err.message : 'Something went wrong')
      } finally {
        if (!controller.signal.aborted && requestIdRef.current === requestId) {
          if (abortControllerRef.current === controller) {
            abortControllerRef.current = null
          }
          setLoadedToken(token)
          setLoading(false)
        }
      }
    }

    void loadRooms()

    return () => {
      controller.abort()
      abortControllerRef.current?.abort()
      abortControllerRef.current = null
    }
  }, [token])

  function startEdit(room: Room) {
    setEditingId(room.id)
    setForm({ name: room.name, type: room.type, capacity: room.capacity, status: room.status })
  }

  function cancelEdit() {
    setEditingId(null)
    setForm(emptyForm)
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    setSaving(true)
    setError('')
    try {
      const url = editingId ? `${API_BASE_URL}/rooms/${editingId}` : `${API_BASE_URL}/rooms`
      const method = editingId ? 'PUT' : 'POST'
      const response = await apiFetch(url, {
        method,
        headers: {
          'Content-Type': 'application/json',
          Authorization: `Bearer ${token}`,
        },
        body: JSON.stringify(form),
      })
      if (!response.ok) {
        const data = await response.json()
        throw new Error(data.message || 'Save failed')
      }
      cancelEdit()
      await fetchRooms()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Something went wrong')
    } finally {
      setSaving(false)
    }
  }

  async function handleDelete(id: number) {
    if (!confirm('Delete this room? Its schedule sessions will also be removed.')) return
    const authHeaders = { Authorization: `Bearer ${token}`, Accept: 'application/json' }
    try {
      let response = await apiFetch(`${API_BASE_URL}/rooms/${id}`, {
        method: 'DELETE',
        headers: authHeaders,
      })
      // A published schedule still uses this room: make the loss explicit
      // before removing sessions from the timetable of record.
      if (response.status === 409) {
        const data = await response.json()
        if (!confirm(`${data.message}\n\nDelete anyway?`)) return
        response = await apiFetch(`${API_BASE_URL}/rooms/${id}?force=1`, {
          method: 'DELETE',
          headers: authHeaders,
        })
      }
      if (!response.ok) {
        const data = await response.json().catch(() => ({}))
        throw new Error(data.message || 'Delete failed')
      }
      await fetchRooms()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Something went wrong')
    }
  }

  return (
    <div className="min-h-screen bg-gray-100 p-8">
      <div className="max-w-3xl mx-auto">
        <Link
          to="/dashboard"
          className="btn-navy-outline mb-4"
        >
          ← Back to Dashboard
        </Link>

        <h1 className="text-2xl font-bold text-gray-800 mb-6">Manage Rooms</h1>

        <form onSubmit={handleSubmit} className="bg-white rounded-lg shadow-md p-6 mb-6 space-y-4">
          <h2 className="font-semibold text-gray-800">{editingId ? 'Edit Room' : 'Add Room'}</h2>
          <div className="grid grid-cols-2 gap-4">
            <input
              value={form.name}
              onChange={(e) => setForm({ ...form, name: e.target.value })}
              placeholder="Name (e.g. R101)"
              required
              className="border border-gray-300 rounded-md px-3 py-2"
            />
            <select
              value={form.type}
              onChange={(e) => setForm({ ...form, type: e.target.value })}
              className="border border-gray-300 rounded-md px-3 py-2"
            >
              {ROOM_TYPES.map((t) => (
                <option key={t.value} value={t.value}>{t.label}</option>
              ))}
            </select>
            <input
              type="number"
              value={form.capacity}
              onChange={(e) => setForm({ ...form, capacity: Number(e.target.value) })}
              placeholder="Capacity"
              required
              className="border border-gray-300 rounded-md px-3 py-2"
            />
            <select
              value={form.status}
              onChange={(e) => setForm({ ...form, status: e.target.value })}
              className="border border-gray-300 rounded-md px-3 py-2"
            >
              <option value="available">Available</option>
              <option value="under_maintenance">Under Maintenance</option>
              <option value="inactive">Inactive</option>
            </select>
          </div>
          {error && <p className="text-red-600 text-sm">{error}</p>}
          <div className="flex gap-2">
            <button
              type="submit"
              disabled={saving}
              className="bg-blue-600 text-white px-4 py-2 rounded-md hover:bg-blue-700 transition disabled:opacity-50"
            >
              {saving ? 'Saving...' : editingId ? 'Update Room' : 'Add Room'}
            </button>
            {editingId && (
              <button
                type="button"
                onClick={cancelEdit}
                className="bg-gray-200 text-gray-800 px-4 py-2 rounded-md hover:bg-gray-300 transition"
              >
                Cancel
              </button>
            )}
          </div>
        </form>

        <div className="bg-white rounded-lg shadow-md overflow-hidden">
          {isLoading ? (
            <p className="p-4 text-gray-500">Loading rooms...</p>
          ) : (
            <table className="w-full text-left">
              <thead className="bg-gray-800 text-white">
                <tr>
                  <th className="p-3">Name</th>
                  <th className="p-3">Type</th>
                  <th className="p-3">Capacity</th>
                  <th className="p-3">Status</th>
                  <th className="p-3">Actions</th>
                </tr>
              </thead>
              <tbody>
                {rooms.map((r) => (
                  <tr key={r.id} className="border-t border-gray-200">
                    <td className="p-3">{r.name}</td>
                    <td className="p-3 capitalize">{r.type.replace('_', ' ')}</td>
                    <td className="p-3">{r.capacity}</td>
                    <td className="p-3 capitalize">{r.status.replace('_', ' ')}</td>
                    <td className="p-3 space-x-2">
                      <button onClick={() => startEdit(r)} className="text-blue-600 hover:underline">
                        Edit
                      </button>
                      <button onClick={() => handleDelete(r.id)} className="text-red-600 hover:underline">
                        Delete
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>
      </div>
    </div>
  )
}
