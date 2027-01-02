import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { formatTime12h, formatTimeRange } from '../src/utils/time.ts'

const __dirname = dirname(fileURLToPath(import.meta.url))
const frontendRoot = resolve(__dirname, '..')

test('formatTime12h handles midnight, morning, half-hour, noon, afternoon, late evening, HH:MM:SS, and empty inputs', () => {
  assert.equal(formatTime12h('00:00'), '12:00 AM')
  assert.equal(formatTime12h('00:30'), '12:30 AM')
  assert.equal(formatTime12h('07:00'), '7:00 AM')
  assert.equal(formatTime12h('07:30'), '7:30 AM')
  assert.equal(formatTime12h('12:00'), '12:00 PM')
  assert.equal(formatTime12h('12:30'), '12:30 PM')
  assert.equal(formatTime12h('13:00'), '1:00 PM')
  assert.equal(formatTime12h('16:00'), '4:00 PM')
  assert.equal(formatTime12h('23:00'), '11:00 PM')
  assert.equal(formatTime12h('23:30'), '11:30 PM')
  assert.equal(formatTime12h('07:00:00'), '7:00 AM')
  assert.equal(formatTime12h('14:30:00'), '2:30 PM')
  assert.equal(formatTime12h(''), '')
  assert.equal(formatTime12h(null), '')
  assert.equal(formatTime12h(undefined), '')
})

test('formatTimeRange formats 24-hour ranges accurately across all clock boundaries', () => {
  assert.equal(formatTimeRange('00:00', '01:00'), '12:00 AM–1:00 AM')
  assert.equal(formatTimeRange('07:00', '10:00'), '7:00 AM–10:00 AM')
  assert.equal(formatTimeRange('07:30', '09:30'), '7:30 AM–9:30 AM')
  assert.equal(formatTimeRange('11:00', '12:00'), '11:00 AM–12:00 PM')
  assert.equal(formatTimeRange('12:00', '13:00'), '12:00 PM–1:00 PM')
  assert.equal(formatTimeRange('13:00', '16:00'), '1:00 PM–4:00 PM')
  assert.equal(formatTimeRange('23:00', '23:30'), '11:00 PM–11:30 PM')
  assert.equal(formatTimeRange('07:00:00', '10:30:00'), '7:00 AM–10:30 AM')
  assert.equal(formatTimeRange('', ''), '')
  assert.equal(formatTimeRange(null, undefined), '')
})

test('ScheduleSessionEditor uses formatTimeRange for display while keeping raw 24-hour values in form and serialization', () => {
  const editor = readFileSync(
    resolve(frontendRoot, 'src/pages/admin/ScheduleSessionEditor.tsx'),
    'utf8',
  )

  assert.match(editor, /import\s*\{[^}]*formatTimeRange[^}]*\}\s*from\s*'\.\.\/\.\.\/utils\/time'/)
  assert.match(editor, /formatTimeRange\(meeting\.start_time,\s*meeting\.end_time\)/)
  assert.match(editor, /:\s*'—'/)
  assert.doesNotMatch(editor, /\$\{start\}\s*PM–\$\{end\}\s*PM/)

  // Stored/API serialization remains raw 24-hour strings.
  assert.match(editor, /start_time:\s*meeting\.start_time/)
  assert.match(editor, /end_time:\s*meeting\.end_time/)
  assert.match(editor, /value=\{meeting\.start_time\}/)
  assert.match(editor, /value=\{meeting\.end_time\}/)
})
