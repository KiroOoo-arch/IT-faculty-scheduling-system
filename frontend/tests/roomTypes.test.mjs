import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import {
  formatRoomTypeLabel,
  summarizeRoomTypes,
} from '../src/constants/roomTypes.ts'

const __dirname = dirname(fileURLToPath(import.meta.url))
const frontendRoot = resolve(__dirname, '..')

test('formatRoomTypeLabel maps all four canonical room types accurately', () => {
  assert.equal(formatRoomTypeLabel('lecture'), 'Lecture')
  assert.equal(formatRoomTypeLabel('computer_lab'), 'Computer Lab')
  assert.equal(formatRoomTypeLabel('electronics_lab'), 'Electronics Lab')
  assert.equal(formatRoomTypeLabel('science_lab'), 'Science Lab')
})

test('formatRoomTypeLabel handles null, empty, and unknown types without mislabeling as Lecture', () => {
  assert.equal(formatRoomTypeLabel(null), 'Unknown')
  assert.equal(formatRoomTypeLabel(undefined), 'Unknown')
  assert.equal(formatRoomTypeLabel(''), 'Unknown')
  assert.equal(formatRoomTypeLabel('   '), 'Unknown')
  assert.equal(formatRoomTypeLabel('___'), 'Unknown')

  assert.equal(formatRoomTypeLabel('workshop_lab'), 'Workshop Lab')
  assert.equal(formatRoomTypeLabel('audio-visual'), 'Audio Visual')
  assert.notEqual(formatRoomTypeLabel('workshop_lab'), 'Lecture')
  assert.notEqual(formatRoomTypeLabel('electronics_lab'), 'Lecture')
})

test('summarizeRoomTypes accounts for the 13-room BIT/ELEC demo dataset accurately', () => {
  const demoRooms = [
    ...Array.from({ length: 7 }, () => ({ type: 'lecture' })),
    ...Array.from({ length: 3 }, () => ({ type: 'computer_lab' })),
    ...Array.from({ length: 3 }, () => ({ type: 'electronics_lab' })),
  ]

  assert.equal(
    summarizeRoomTypes(demoRooms),
    '7 lecture, 3 computer labs, 3 electronics labs',
  )
})

test('summarizeRoomTypes handles singular/plural wording, empty arrays, and unrecognized types', () => {
  assert.equal(summarizeRoomTypes([]), '0 rooms')

  assert.equal(
    summarizeRoomTypes([
      { type: 'lecture' },
      { type: 'computer_lab' },
      { type: 'electronics_lab' },
      { type: 'science_lab' },
    ]),
    '1 lecture, 1 computer lab, 1 electronics lab, 1 science lab',
  )

  assert.equal(
    summarizeRoomTypes([
      { type: 'science_lab' },
      { type: 'science_lab' },
      { type: 'workshop_lab' },
      { type: null },
    ]),
    '2 science labs, 2 other',
  )
})

test('ReportsPage uses shared room-type helpers without binary Lecture fallback or in-place sort mutation', () => {
  const reportsPage = readFileSync(
    resolve(frontendRoot, 'src/pages/admin/ReportsPage.tsx'),
    'utf8',
  )

  assert.match(reportsPage, /import\s*\{[^}]*formatRoomTypeLabel[^}]*summarizeRoomTypes[^}]*\}\s*from\s*'\.\.\/\.\.\/constants\/roomTypes'/)
  assert.match(reportsPage, /detail:\s*summarizeRoomTypes\(rooms\)/)
  assert.match(reportsPage, /formatRoomTypeLabel\(r\.type\)/)
  assert.match(reportsPage, /\[\.\.\.rooms\]\.sort\(/)
  assert.doesNotMatch(reportsPage, /r\.type === 'computer_lab' \? 'Computer Lab' : 'Lecture'/)
})
