import { useEffect, useRef, useState } from 'react'

/*
 * Reauthentication prompt for the account-administration actions that write
 * credential state: creating an administrator, changing a password, deleting an
 * account. The server decides whether the confirmation is valid and how many
 * failures an account may spend; this dialog only collects the password and
 * relays the answer.
 *
 * The value lives in component state and nowhere else: it is never put in
 * localStorage, sessionStorage, a cookie, the URL or a log line, and it is
 * dropped as soon as the dialog closes or the request it was sent with settles.
 * A missing value never reaches the network.
 */
type PasswordConfirmDialogProps = {
  open: boolean
  title: string
  description: string
  confirmLabel: string
  busy?: boolean
  /** Request-level failure (e.g. an account throttle). */
  error?: string
  /** A field error returned for `current_password`. */
  passwordError?: string
  onCancel: () => void
  onSubmit: (currentPassword: string) => void | Promise<void>
}

export default function PasswordConfirmDialog(props: PasswordConfirmDialogProps) {
  // Unmounting the inner dialog when closed destroys password state from memory immediately.
  if (!props.open) return null
  return <PasswordConfirmDialogContent {...props} />
}

function PasswordConfirmDialogContent({
  title,
  description,
  confirmLabel,
  busy = false,
  error = '',
  passwordError = '',
  onCancel,
  onSubmit,
}: PasswordConfirmDialogProps) {
  const [password, setPassword] = useState('')
  const [localError, setLocalError] = useState('')
  const inputRef = useRef<HTMLInputElement>(null)

  useEffect(() => {
    inputRef.current?.focus()
  }, [])

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    if (busy) return

    if (!password) {
      setLocalError('Enter your current password to continue.')
      return
    }

    setLocalError('')
    try {
      await onSubmit(password)
    } finally {
      // Whether the operation succeeded or was refused, the value is not kept.
      setPassword('')
    }
  }

  function handleCancel() {
    if (busy) return
    setPassword('')
    setLocalError('')
    onCancel()
  }

  const shownError = localError || passwordError

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="password-confirm-title"
        className="w-full max-w-md rounded-lg bg-white shadow-xl"
      >
        <form onSubmit={handleSubmit} className="p-6">
          <h2 id="password-confirm-title" className="text-lg font-semibold text-gray-800 mb-2">
            {title}
          </h2>
          <p className="text-sm text-gray-600 mb-4">{description}</p>

          {error && <p className="text-red-600 text-sm mb-3">{error}</p>}

          <label htmlFor="password-confirm-input" className="block text-sm font-medium text-gray-700 mb-1">
            Your current password
          </label>
          <input
            id="password-confirm-input"
            ref={inputRef}
            type="password"
            autoComplete="current-password"
            value={password}
            onChange={(event) => setPassword(event.target.value)}
            disabled={busy}
            aria-invalid={shownError ? true : undefined}
            aria-describedby={shownError ? 'password-confirm-error' : undefined}
            className="w-full border border-gray-300 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
          {shownError && (
            <p id="password-confirm-error" className="text-red-600 text-sm mt-2">
              {shownError}
            </p>
          )}
          <p className="text-gray-500 text-xs mt-2">
            Only your own password confirms this action. It is used once and is not stored.
          </p>

          <div className="flex justify-end gap-2 mt-6">
            <button
              type="button"
              onClick={handleCancel}
              disabled={busy}
              className="bg-gray-200 text-gray-800 px-4 py-2 rounded-md hover:bg-gray-300 transition disabled:opacity-60"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={busy}
              className="bg-blue-600 text-white px-4 py-2 rounded-md hover:bg-blue-700 transition disabled:opacity-60"
            >
              {busy ? 'Working…' : confirmLabel}
            </button>
          </div>
        </form>
      </div>
    </div>
  )
}
