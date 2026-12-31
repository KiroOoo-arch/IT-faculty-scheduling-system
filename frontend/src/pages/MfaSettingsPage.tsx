import { useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { API_BASE_URL, apiFetch, useAuth } from '../context/auth'

/*
 * MFA management for an already-enrolled administrator.
 *
 * The server decides what each action needs: regeneration requires the current
 * password and a valid authenticator code, and disabling requires the same.
 * The recovery codes returned by a regeneration are shown once, in this
 * component's state, and are never persisted.
 */

type MfaStatus = {
  mfa_enabled: boolean
  recovery_codes_remaining: number
}

const fieldClass =
  'w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm text-slate-900 shadow-sm outline-none transition placeholder:text-slate-400 focus:border-[#0a2f9c] focus:ring-4 focus:ring-[#0a2f9c]/15 disabled:bg-slate-50'

export default function MfaSettingsPage() {
  const { token, endRevokedSession } = useAuth()
  const navigate = useNavigate()

  const [status, setStatus] = useState<MfaStatus | null>(null)
  const [loadError, setLoadError] = useState('')
  const [password, setPassword] = useState('')
  const [code, setCode] = useState('')
  const [useRecoveryCode, setUseRecoveryCode] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [recoveryCodes, setRecoveryCodes] = useState<string[]>([])
  const [acknowledged, setAcknowledged] = useState(false)

  useEffect(() => {
    let cancelled = false

    apiFetch(`${API_BASE_URL}/mfa/status`, {
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
    })
      .then((response) => (response.ok ? response.json() : Promise.reject(new Error('status'))))
      .then((data: MfaStatus) => {
        if (!cancelled) setStatus(data)
      })
      .catch(() => {
        if (!cancelled) setLoadError('Your two-factor status could not be loaded.')
      })

    return () => {
      cancelled = true
    }
  }, [token])

  function resetSecrets() {
    setPassword('')
    setCode('')
  }

  async function regenerate(e: React.FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError('')
    setNotice('')

    try {
      const response = await apiFetch(`${API_BASE_URL}/mfa/recovery-codes/regenerate`, {
        method: 'POST',
        headers: {
          Authorization: `Bearer ${token}`,
          Accept: 'application/json',
          'Content-Type': 'application/json',
        },
        body: JSON.stringify({ password, code: code.trim() }),
      })
      const data = await response.json().catch(() => ({}))

      if (!response.ok) {
        setError(data?.message || 'The codes could not be regenerated.')
        return
      }

      resetSecrets()
      setAcknowledged(false)
      setRecoveryCodes(Array.isArray(data.recovery_codes) ? data.recovery_codes : [])
      setStatus((current) =>
        current ? { ...current, recovery_codes_remaining: data.recovery_codes?.length ?? 10 } : current,
      )
    } catch {
      setError('The server could not be reached. Please try again.')
    } finally {
      setBusy(false)
    }
  }

  async function disable(e: React.FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError('')
    setNotice('')

    try {
      const response = await apiFetch(`${API_BASE_URL}/mfa/disable`, {
        method: 'POST',
        headers: {
          Authorization: `Bearer ${token}`,
          Accept: 'application/json',
          'Content-Type': 'application/json',
        },
        body: JSON.stringify({
          password,
          code: code.trim(),
          ...(useRecoveryCode ? { use_recovery_code: true } : {}),
        }),
      })
      const data = await response.json().catch(() => ({}))

      if (!response.ok) {
        setError(data?.message || 'Two-factor authentication could not be disabled.')
        return
      }

      resetSecrets()
      // Disabling revokes the tokens issued before it, including this one.
      endRevokedSession()
      navigate('/login', { replace: true })
    } catch {
      setError('The server could not be reached. Please try again.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="min-h-screen bg-slate-100 px-4 py-10 sm:px-6">
      <div className="mx-auto max-w-2xl">
        <div className="flex items-center justify-between gap-4">
          <h1 className="text-xl font-bold text-slate-900">Security settings</h1>
          <Link to="/dashboard" className="text-sm font-semibold text-[#0a2f9c] hover:underline">
            ← Back to dashboard
          </Link>
        </div>

        <div className="mt-4 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xl shadow-slate-900/5">
          <div className="h-1.5 bg-[#ffc000]" />
          <div className="px-6 py-7 sm:px-8">
            {loadError && (
              <p role="alert" className="rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-sm text-red-700">
                {loadError}
              </p>
            )}

            {!loadError && !status && <p role="status" className="text-sm text-slate-600">Loading status…</p>}

            {status && (
              <dl className="flex flex-wrap gap-x-8 gap-y-2 text-sm">
                <div className="flex gap-2">
                  <dt className="text-slate-500">Second factor</dt>
                  <dd className="font-semibold text-slate-900">{status.mfa_enabled ? 'Enabled' : 'Not enabled'}</dd>
                </div>
                <div className="flex gap-2">
                  <dt className="text-slate-500">Unused recovery codes</dt>
                  <dd className="font-semibold text-slate-900">{status.recovery_codes_remaining}</dd>
                </div>
              </dl>
            )}

            {recoveryCodes.length > 0 && (
              <section className="mt-6 rounded-lg border border-slate-200 bg-slate-50 p-4">
                <h2 className="text-sm font-semibold text-slate-800">New recovery codes</h2>
                <p className="mt-1 text-xs text-slate-600">
                  Shown once. Each code works a single time. The previous codes no longer work.
                </p>
                <ul className="mt-3 grid grid-cols-2 gap-2 font-mono text-sm text-slate-800">
                  {recoveryCodes.map((recoveryCode) => (
                    <li key={recoveryCode}>{recoveryCode}</li>
                  ))}
                </ul>
                <label className="mt-4 flex cursor-pointer items-start gap-3 text-sm text-slate-800">
                  <input
                    type="checkbox"
                    checked={acknowledged}
                    onChange={(event) => setAcknowledged(event.target.checked)}
                    className="mt-0.5 h-4 w-4 flex-none rounded border-slate-400 text-[#0a2f9c]"
                  />
                  <span>I have saved these codes somewhere safe.</span>
                </label>
                <button
                  type="button"
                  disabled={!acknowledged}
                  onClick={() => {
                    setRecoveryCodes([])
                    setAcknowledged(false)
                    setNotice('Recovery codes saved.')
                  }}
                  className="mt-4 rounded-lg bg-[#0a2f9c] px-4 py-2 text-sm font-semibold text-white transition hover:bg-[#08257d] disabled:cursor-not-allowed disabled:opacity-40"
                >
                  Done
                </button>
              </section>
            )}

            {notice && !error && (
              <p role="status" className="mt-4 rounded-lg border border-green-200 bg-green-50 px-3 py-2.5 text-sm text-green-800">
                {notice}
              </p>
            )}

            {error && (
              <p role="alert" className="mt-4 rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-sm text-red-700">
                {error}
              </p>
            )}

            {status?.mfa_enabled && (
              <form onSubmit={regenerate} className="mt-7 space-y-4 border-t border-slate-200 pt-6">
                <h2 className="text-sm font-semibold text-slate-800">Regenerate recovery codes</h2>
                <p className="text-xs leading-relaxed text-slate-600">
                  Confirm your password and a current authenticator code. The existing codes are replaced.
                </p>

                <div>
                  <label htmlFor="mfa-settings-password" className="mb-1.5 block text-sm font-medium text-slate-700">
                    Current password
                  </label>
                  <input
                    id="mfa-settings-password"
                    type="password"
                    value={password}
                    onChange={(event) => setPassword(event.target.value)}
                    autoComplete="current-password"
                    required
                    className={fieldClass}
                  />
                </div>

                <div>
                  <label htmlFor="mfa-settings-code" className="mb-1.5 block text-sm font-medium text-slate-700">
                    {useRecoveryCode ? 'Recovery code' : 'Authenticator code'}
                  </label>
                  <input
                    id="mfa-settings-code"
                    value={code}
                    onChange={(event) => setCode(event.target.value)}
                    inputMode={useRecoveryCode ? 'text' : 'numeric'}
                    autoComplete="one-time-code"
                    maxLength={useRecoveryCode ? 9 : 6}
                    required
                    className={fieldClass}
                    placeholder={useRecoveryCode ? 'ABCD-EFGH' : '123456'}
                  />
                  <button
                    type="button"
                    onClick={() => {
                      setUseRecoveryCode((current) => !current)
                      setCode('')
                    }}
                    className="mt-2 text-xs font-semibold text-[#0a2f9c] hover:underline"
                  >
                    {useRecoveryCode ? 'Use an authenticator code' : 'Use a recovery code'}
                  </button>
                  {useRecoveryCode && (
                    <p className="mt-2 text-xs text-amber-800">
                      Regenerating with a recovery code is not accepted by the server; switch back to the
                      authenticator code to replace the set.
                    </p>
                  )}
                </div>

                <button
                  type="submit"
                  disabled={busy || password === '' || code.trim() === ''}
                  className="rounded-lg bg-[#0a2f9c] px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-[#08257d] disabled:cursor-not-allowed disabled:opacity-40"
                >
                  {busy ? 'Working…' : 'Regenerate codes'}
                </button>
              </form>
            )}

            {status?.mfa_enabled && (
              <form onSubmit={disable} className="mt-8 space-y-4 border-t border-slate-200 pt-6">
                <h2 className="text-sm font-semibold text-slate-800">Disable two-factor authentication</h2>
                <p className="text-xs leading-relaxed text-slate-600">
                  Disabling removes the second factor and revokes the tokens issued before it. You will have to enrol
                  again before the scheduling functions are available.
                </p>

                <button
                  type="submit"
                  disabled={busy || password === '' || code.trim() === ''}
                  className="rounded-lg border border-red-300 bg-red-50 px-4 py-2.5 text-sm font-semibold text-red-700 transition hover:bg-red-100 disabled:cursor-not-allowed disabled:opacity-40"
                >
                  {busy ? 'Working…' : 'Disable two-factor authentication'}
                </button>
              </form>
            )}
          </div>
        </div>
      </div>
    </div>
  )
}
