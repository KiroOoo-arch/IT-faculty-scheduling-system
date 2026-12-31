import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { API_BASE_URL, apiFetch, useAuth } from '../context/auth'
import { SYSTEM_ORG } from '../constants/system'

/*
 * Forced enrollment for an administrator whose account has no second factor.
 *
 * The server issued a restricted token after the password step: it is accepted
 * only by the MFA endpoints, and every business route answers 403 to it. This
 * page therefore runs entirely inside the restricted state.
 *
 * Everything secret on this screen — the enrollment token, the TOTP secret, the
 * otpauth URI and the ten recovery codes — lives in component state and is
 * never written to storage, the URL or a log. Leaving the page abandons the
 * enrollment; the account simply logs in again and starts over.
 */

type Step = 'password' | 'scan' | 'codes'

type Enrollment = {
  enrollmentToken: string
  secret: string
  qrCodeSvg: string
  otpauthUri: string
}

/** The QR image is rendered as an image, never injected as markup. */
function safeQrDataUri(svg: unknown): string | null {
  if (typeof svg !== 'string') return null
  const trimmed = svg.trimStart()
  if (!/^<svg[\s>]/i.test(trimmed)) return null
  // Reject anything script-bearing before it is placed in an <img src>.
  if (/<script|onload\s*=|onerror\s*=|javascript:/i.test(trimmed)) return null
  return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(trimmed)}`
}

const fieldClass =
  'w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm text-slate-900 shadow-sm outline-none transition placeholder:text-slate-400 focus:border-[#0a2f9c] focus:ring-4 focus:ring-[#0a2f9c]/15 disabled:bg-slate-50'

export default function MfaEnrollPage() {
  const { token, endRevokedSession, logout } = useAuth()
  const navigate = useNavigate()

  const [step, setStep] = useState<Step>('password')
  const [password, setPassword] = useState('')
  const [code, setCode] = useState('')
  const [enrollment, setEnrollment] = useState<Enrollment | null>(null)
  const [recoveryCodes, setRecoveryCodes] = useState<string[]>([])
  const [acknowledged, setAcknowledged] = useState(false)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')

  const authHeaders = {
    Authorization: `Bearer ${token}`,
    Accept: 'application/json',
  }

  async function startEnrollment(e: React.FormEvent) {
    e.preventDefault()
    setSaving(true)
    setError('')

    try {
      const response = await apiFetch(`${API_BASE_URL}/mfa/enroll`, {
        method: 'POST',
        headers: { ...authHeaders, 'Content-Type': 'application/json' },
        body: JSON.stringify({ password }),
      })
      const data = await response.json().catch(() => ({}))

      if (!response.ok) {
        setError(data?.message || 'Enrollment could not be started.')
        return
      }

      setEnrollment({
        enrollmentToken: data.enrollment_token,
        secret: data.secret,
        qrCodeSvg: data.qr_code_svg,
        otpauthUri: data.otpauth_uri,
      })
      // The password is not needed again on this screen.
      setPassword('')
      setStep('scan')
    } catch {
      setError('The server could not be reached. Please try again.')
    } finally {
      setSaving(false)
    }
  }

  async function confirmEnrollment(e: React.FormEvent) {
    e.preventDefault()
    if (!enrollment) return

    setSaving(true)
    setError('')

    try {
      const response = await apiFetch(`${API_BASE_URL}/mfa/enroll/confirm`, {
        method: 'POST',
        headers: { ...authHeaders, 'Content-Type': 'application/json' },
        body: JSON.stringify({ enrollment_token: enrollment.enrollmentToken, code: code.trim() }),
      })
      const data = await response.json().catch(() => ({}))

      if (!response.ok) {
        setError(data?.message || 'The code could not be confirmed.')
        return
      }

      // The secret and enrollment token are useless now; the codes are the only
      // thing the person still needs.
      setEnrollment(null)
      setCode('')
      setRecoveryCodes(Array.isArray(data.recovery_codes) ? data.recovery_codes : [])
      setStep('codes')
    } catch {
      setError('The server could not be reached. Please try again.')
    } finally {
      setSaving(false)
    }
  }

  function finish() {
    // Confirmation revokes the restricted token, so this session is already
    // dead server-side: drop it and sign in again with the second factor.
    endRevokedSession()
    navigate('/login', { replace: true })
  }

  const qrSrc = enrollment ? safeQrDataUri(enrollment.qrCodeSvg) : null

  return (
    <div className="min-h-screen bg-slate-100 px-4 py-10 sm:px-6">
      <div className="mx-auto max-w-2xl">
        <p className="text-[11px] font-semibold uppercase tracking-[0.18em] text-[#0a2f9c]">{SYSTEM_ORG}</p>

        <div className="mt-4 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xl shadow-slate-900/5">
          <div className="h-1.5 bg-[#ffc000]" />

          <div className="px-6 py-7 sm:px-8">
            {step === 'password' && (
              <>
                <h1 className="text-xl font-bold text-slate-900">Set up two-factor authentication</h1>
                <p className="mt-2 text-sm leading-relaxed text-slate-600">
                  Administrator accounts need a second factor before the scheduling functions can be used. Confirm
                  your password to begin.
                </p>

                <form onSubmit={startEnrollment} className="mt-6 space-y-4">
                  <div>
                    <label htmlFor="mfa-enroll-password" className="mb-1.5 block text-sm font-medium text-slate-700">
                      Current password
                    </label>
                    <input
                      id="mfa-enroll-password"
                      type="password"
                      value={password}
                      onChange={(event) => setPassword(event.target.value)}
                      required
                      autoComplete="current-password"
                      autoFocus
                      disabled={saving}
                      className={fieldClass}
                    />
                  </div>

                  {error && (
                    <p role="alert" className="rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-sm text-red-700">
                      {error}
                    </p>
                  )}

                  <button
                    type="submit"
                    disabled={saving || password === ''}
                    className="w-full rounded-lg bg-[#0a2f9c] px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-[#08257d] focus-visible:ring-4 focus-visible:ring-[#0a2f9c]/30 disabled:cursor-not-allowed disabled:opacity-40"
                  >
                    {saving ? 'Preparing…' : 'Continue'}
                  </button>
                  <button
                    type="button"
                    onClick={logout}
                    className="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50"
                  >
                    Sign out
                  </button>
                </form>
              </>
            )}

            {step === 'scan' && enrollment && (
              <>
                <h1 className="text-xl font-bold text-slate-900">Scan this code</h1>
                <p className="mt-2 text-sm leading-relaxed text-slate-600">
                  Add the account to an authenticator app, then enter the six-digit code it shows.
                </p>

                <div className="mt-6 flex flex-col items-center gap-4 sm:flex-row sm:items-start">
                  {qrSrc ? (
                    <img
                      src={qrSrc}
                      alt="QR code for adding this account to an authenticator app"
                      width={176}
                      height={176}
                      className="h-44 w-44 rounded-lg border border-slate-200 bg-white p-2"
                    />
                  ) : (
                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                      The QR image could not be displayed. Use the setup key below.
                    </p>
                  )}

                  <div className="min-w-0 flex-1">
                    <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Setup key</p>
                    <code className="mt-1 block break-all rounded-lg bg-slate-100 px-3 py-2 font-mono text-sm text-slate-800">
                      {enrollment.secret}
                    </code>
                    <p className="mt-2 text-xs leading-relaxed text-slate-500">
                      Keep this key private: it can generate valid sign-in codes.
                    </p>
                  </div>
                </div>

                <form onSubmit={confirmEnrollment} className="mt-6 space-y-4">
                  <div>
                    <label htmlFor="mfa-enroll-code" className="mb-1.5 block text-sm font-medium text-slate-700">
                      Six-digit code
                    </label>
                    <input
                      id="mfa-enroll-code"
                      value={code}
                      onChange={(event) => setCode(event.target.value)}
                      inputMode="numeric"
                      autoComplete="one-time-code"
                      maxLength={6}
                      required
                      className={fieldClass}
                      placeholder="123456"
                    />
                  </div>

                  {error && (
                    <p role="alert" className="rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-sm text-red-700">
                      {error}
                    </p>
                  )}

                  <button
                    type="submit"
                    disabled={saving || code.trim().length !== 6}
                    className="w-full rounded-lg bg-[#0a2f9c] px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-[#08257d] disabled:cursor-not-allowed disabled:opacity-40"
                  >
                    {saving ? 'Confirming…' : 'Confirm and enable'}
                  </button>
                </form>
              </>
            )}

            {step === 'codes' && (
              <>
                <h1 className="text-xl font-bold text-slate-900">Save your recovery codes</h1>
                <p className="mt-2 text-sm leading-relaxed text-slate-600">
                  These ten codes are shown once. Each one signs you in when the authenticator is unavailable, and each
                  can be used only once.
                </p>

                <ul className="mt-5 grid grid-cols-2 gap-2 rounded-lg border border-slate-200 bg-slate-50 p-4 font-mono text-sm text-slate-800">
                  {recoveryCodes.map((recoveryCode) => (
                    <li key={recoveryCode}>{recoveryCode}</li>
                  ))}
                </ul>

                <div className="mt-4 flex flex-wrap gap-3">
                  <button
                    type="button"
                    onClick={() => {
                      void navigator.clipboard?.writeText(recoveryCodes.join('\n'))
                    }}
                    className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 transition hover:bg-slate-50"
                  >
                    Copy codes
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      const blob = new Blob([recoveryCodes.join('\n')], { type: 'text/plain' })
                      const url = URL.createObjectURL(blob)
                      const link = document.createElement('a')
                      link.href = url
                      link.download = 'mfa-recovery-codes.txt'
                      link.click()
                      URL.revokeObjectURL(url)
                    }}
                    className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 transition hover:bg-slate-50"
                  >
                    Download
                  </button>
                </div>

                <label className="mt-5 flex cursor-pointer items-start gap-3 text-sm text-slate-800">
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
                  onClick={finish}
                  disabled={!acknowledged}
                  className="mt-5 w-full rounded-lg bg-[#0a2f9c] px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-[#08257d] disabled:cursor-not-allowed disabled:opacity-40"
                >
                  Continue to sign in
                </button>
              </>
            )}
          </div>
        </div>

        <p className="mt-4 text-center text-xs leading-relaxed text-slate-500">
          Two-factor authentication protects the timetable and the accounts it belongs to.
        </p>
      </div>
    </div>
  )
}
