// Canonical room types — single source of truth for both the Rooms page
// (a room's actual type) and the Subjects page (the lab_room_type a
// subject's lab sessions require). Keep both sides speaking the same
// vocabulary so the room-type-matching constraint always has matches.
export const ROOM_TYPES: { value: string; label: string }[] = [
  { value: 'lecture', label: 'Lecture' },
  { value: 'computer_lab', label: 'Computer Lab' },
  { value: 'science_lab', label: 'Science Lab' },
  { value: 'electronics_lab', label: 'Electronics Lab' },
]

// Lab-capable types, for the Subjects "Lab Room Type" dropdown
// (everything except plain 'lecture').
export const LAB_ROOM_TYPES = ROOM_TYPES.filter((t) => t.value !== 'lecture')

const ROOM_TYPE_LABEL_BY_VALUE = new Map(ROOM_TYPES.map((t) => [t.value, t.label]))

/**
 * Format a room type code for display.
 *
 * Canonical types resolve from ROOM_TYPES. Unknown non-empty types are
 * humanized rather than silently mislabeled as "Lecture", and empty/null
 * values display as "Unknown".
 */
export function formatRoomTypeLabel(type?: string | null): string {
  const trimmed = typeof type === 'string' ? type.trim() : ''
  if (!trimmed) return 'Unknown'

  const canonical = ROOM_TYPE_LABEL_BY_VALUE.get(trimmed.toLowerCase())
  if (canonical) return canonical

  const humanized = trimmed
    .split(/[_\-\s]+/)
    .filter(Boolean)
    .map((word) => word.charAt(0).toUpperCase() + word.slice(1).toLowerCase())
    .join(' ')

  return humanized || 'Unknown'
}

/**
 * Build an accurate room-category breakdown for overview cards so every room
 * in the collection is counted without omitting electronics labs, science
 * labs, or unrecognized types.
 */
export function summarizeRoomTypes(rooms: readonly { type?: string | null }[]): string {
  if (rooms.length === 0) return '0 rooms'

  let lecture = 0
  let computerLab = 0
  let electronicsLab = 0
  let scienceLab = 0
  let other = 0

  for (const room of rooms) {
    const normalized = typeof room.type === 'string' ? room.type.trim().toLowerCase() : ''
    if (normalized === 'lecture') lecture += 1
    else if (normalized === 'computer_lab') computerLab += 1
    else if (normalized === 'electronics_lab') electronicsLab += 1
    else if (normalized === 'science_lab') scienceLab += 1
    else other += 1
  }

  const parts: string[] = []
  if (lecture > 0) parts.push(`${lecture} lecture`)
  if (computerLab > 0) parts.push(`${computerLab} ${computerLab === 1 ? 'computer lab' : 'computer labs'}`)
  if (electronicsLab > 0) parts.push(`${electronicsLab} ${electronicsLab === 1 ? 'electronics lab' : 'electronics labs'}`)
  if (scienceLab > 0) parts.push(`${scienceLab} ${scienceLab === 1 ? 'science lab' : 'science labs'}`)
  if (other > 0) parts.push(`${other} other`)

  return parts.join(', ')
}
