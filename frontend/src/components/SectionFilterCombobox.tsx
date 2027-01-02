import {
  useCallback,
  useEffect,
  useId,
  useLayoutEffect,
  useMemo,
  useRef,
  useState,
  type KeyboardEvent,
  type MouseEvent as ReactMouseEvent,
} from 'react'
import { createPortal } from 'react-dom'
import type { DepartmentOption, SectionFilterOption } from '../utils/scheduleReviewFilters'
import {
  computeDownwardDropdownPosition,
  computeScrollAdjustmentForDownwardOpen,
  filterAndGroupSectionOptions,
  findSelectedItemIndex,
  getNextActiveIndex,
  resolveTriggerDisplayLabel,
  type DownwardDropdownPosition,
} from '../utils/sectionFilterCombobox'

type SectionFilterComboboxProps = {
  options: readonly SectionFilterOption[]
  departments?: readonly DepartmentOption[]
  value: string
  onChange: (nextSectionId: string) => void
  'aria-label'?: string
}

function findNearestScrollableAncestor(element: HTMLElement | null): HTMLElement | null {
  let current = element?.parentElement ?? null
  while (current && current !== document.body && current !== document.documentElement) {
    const style = window.getComputedStyle(current)
    const overflowY = style.overflowY
    const isScrollable =
      (overflowY === 'auto' || overflowY === 'scroll' || overflowY === 'overlay') &&
      current.scrollHeight > current.clientHeight
    if (isScrollable) {
      return current
    }
    current = current.parentElement
  }
  return null
}

const TABBABLE_SELECTOR = [
  'a[href]',
  'button:not([disabled])',
  'input:not([disabled]):not([type="hidden"])',
  'select:not([disabled])',
  'textarea:not([disabled])',
  '[tabindex]:not([tabindex="-1"])',
].join(', ')

function isVisibleTabbableElement(el: HTMLElement): boolean {
  if (el.tabIndex < 0) return false
  if (el.getAttribute('aria-hidden') === 'true') return false
  if (el.offsetParent === null && window.getComputedStyle(el).position !== 'fixed') {
    return false
  }
  return true
}

function findAdjacentTabbableElement(
  triggerEl: HTMLElement,
  panelEl: HTMLElement | null,
  direction: 'next' | 'prev',
): HTMLElement | null {
  const candidates = Array.from(document.querySelectorAll<HTMLElement>(TABBABLE_SELECTOR)).filter(
    (el) => {
      if (el === triggerEl) return true
      if (panelEl?.contains(el)) return false
      return isVisibleTabbableElement(el)
    },
  )
  const triggerIndex = candidates.indexOf(triggerEl)
  if (triggerIndex < 0) return null
  const targetIndex = direction === 'next' ? triggerIndex + 1 : triggerIndex - 1
  return targetIndex >= 0 && targetIndex < candidates.length ? candidates[targetIndex] : null
}

function getViewportSize(): { width: number; height: number } {
  const vv = window.visualViewport
  return {
    width: vv ? Math.round(vv.width) : window.innerWidth,
    height: vv ? Math.round(vv.height) : window.innerHeight,
  }
}

export default function SectionFilterCombobox({
  options,
  departments,
  value,
  onChange,
  'aria-label': ariaLabel = 'Section',
}: SectionFilterComboboxProps) {
  const instanceId = useId()
  const listboxId = `${instanceId}-listbox`
  const searchInputId = `${instanceId}-search`

  const triggerRef = useRef<HTMLButtonElement | null>(null)
  const panelRef = useRef<HTMLDivElement | null>(null)
  const searchInputRef = useRef<HTMLInputElement | null>(null)
  const optionRefs = useRef<Map<number, HTMLButtonElement>>(new Map())

  const [isOpen, setIsOpen] = useState(false)
  const [searchQuery, setSearchQuery] = useState('')
  const [activeIndex, setActiveIndex] = useState<number>(-1)
  const [position, setPosition] = useState<DownwardDropdownPosition | null>(null)

  const groupedResult = useMemo(
    () => filterAndGroupSectionOptions(options, searchQuery, departments),
    [options, searchQuery, departments],
  )

  const displayLabel = useMemo(
    () => resolveTriggerDisplayLabel(value, options),
    [value, options],
  )

  const indexByValue = useMemo(() => {
    const map = new Map<string, number>()
    groupedResult.flatItems.forEach((item, idx) => {
      map.set(item.value, idx)
    })
    return map
  }, [groupedResult.flatItems])

  const updatePosition = useCallback(() => {
    const triggerEl = triggerRef.current
    if (!triggerEl) return
    const rect = triggerEl.getBoundingClientRect()
    const viewport = getViewportSize()
    setPosition(
      computeDownwardDropdownPosition({
        triggerRect: rect,
        viewportWidth: viewport.width,
        viewportHeight: viewport.height,
      }),
    )
  }, [])

  const closeMenu = useCallback((restoreFocus: boolean) => {
    setIsOpen(false)
    setSearchQuery('')
    setActiveIndex(-1)
    if (restoreFocus) {
      requestAnimationFrame(() => {
        triggerRef.current?.focus({ preventScroll: true })
      })
    }
  }, [])

  const openMenu = useCallback(() => {
    const triggerEl = triggerRef.current
    if (triggerEl) {
      const initialRect = triggerEl.getBoundingClientRect()
      const viewport = getViewportSize()
      const adjustment = computeScrollAdjustmentForDownwardOpen({
        triggerRect: initialRect,
        viewportHeight: viewport.height,
      })

      if (adjustment.needsScroll && adjustment.scrollDeltaY > 0) {
        const scrollAncestor = findNearestScrollableAncestor(triggerEl)
        if (scrollAncestor) {
          scrollAncestor.scrollTop += adjustment.scrollDeltaY
        } else {
          window.scrollBy(0, adjustment.scrollDeltaY)
        }
      }

      const finalRect = triggerEl.getBoundingClientRect()
      setPosition(
        computeDownwardDropdownPosition({
          triggerRect: finalRect,
          viewportWidth: viewport.width,
          viewportHeight: viewport.height,
        }),
      )
    }

    const initialGroups = filterAndGroupSectionOptions(options, '', departments)
    setSearchQuery('')
    setActiveIndex(findSelectedItemIndex(initialGroups.flatItems, value))
    setIsOpen(true)
  }, [options, departments, value])

  const handleSelectValue = useCallback(
    (nextValue: string) => {
      onChange(nextValue)
      closeMenu(true)
    },
    [onChange, closeMenu],
  )

  // Keep downward-only position synchronized on scroll (including nested containers) and resize.
  useLayoutEffect(() => {
    if (!isOpen) return
    updatePosition()

    const handleReposition = () => updatePosition()
    window.addEventListener('resize', handleReposition)
    window.addEventListener('scroll', handleReposition, true)
    const vv = window.visualViewport
    vv?.addEventListener('resize', handleReposition)
    vv?.addEventListener('scroll', handleReposition)

    return () => {
      window.removeEventListener('resize', handleReposition)
      window.removeEventListener('scroll', handleReposition, true)
      vv?.removeEventListener('resize', handleReposition)
      vv?.removeEventListener('scroll', handleReposition)
    }
  }, [isOpen, updatePosition])

  // Focus search input when opening without triggering browser scroll jumps.
  useEffect(() => {
    if (!isOpen) return
    const frame = requestAnimationFrame(() => {
      searchInputRef.current?.focus({ preventScroll: true })
    })
    return () => cancelAnimationFrame(frame)
  }, [isOpen])

  // Close on outside click.
  useEffect(() => {
    if (!isOpen) return
    function handlePointerDown(event: globalThis.MouseEvent) {
      const target = event.target as Node | null
      if (!target) return
      if (triggerRef.current?.contains(target)) return
      if (panelRef.current?.contains(target)) return
      closeMenu(false)
    }
    document.addEventListener('mousedown', handlePointerDown)
    return () => document.removeEventListener('mousedown', handlePointerDown)
  }, [isOpen, closeMenu])

  // Keep active option visible inside the scrollable listbox.
  useEffect(() => {
    if (!isOpen || activeIndex < 0) return
    const el = optionRefs.current.get(activeIndex)
    if (el && typeof el.scrollIntoView === 'function') {
      el.scrollIntoView({ block: 'nearest' })
    }
  }, [isOpen, activeIndex])

  function handleTriggerClick(event: ReactMouseEvent<HTMLButtonElement>) {
    event.stopPropagation()
    if (isOpen) {
      closeMenu(false)
    } else {
      openMenu()
    }
  }

  function handleTriggerKeyDown(event: KeyboardEvent<HTMLButtonElement>) {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault()
      event.stopPropagation()
      if (!isOpen) {
        openMenu()
      }
    } else if (event.key === 'Escape' && isOpen) {
      event.preventDefault()
      event.stopPropagation()
      closeMenu(true)
    }
  }

  function handleSearchChange(nextQuery: string) {
    setSearchQuery(nextQuery)
    const nextResult = filterAndGroupSectionOptions(options, nextQuery, departments)
    if (nextResult.flatItems.length === 0) {
      setActiveIndex(-1)
    } else {
      setActiveIndex(findSelectedItemIndex(nextResult.flatItems, value))
    }
  }

  function handleSearchKeyDown(event: KeyboardEvent<HTMLInputElement>) {
    const items = groupedResult.flatItems

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === 'Home' || event.key === 'End') {
      event.preventDefault()
      event.stopPropagation()
      setActiveIndex((prev) => getNextActiveIndex(prev, items.length, event.key as 'ArrowDown' | 'ArrowUp' | 'Home' | 'End'))
      return
    }

    if (event.key === 'Enter') {
      event.preventDefault()
      event.stopPropagation()
      if (activeIndex >= 0 && activeIndex < items.length) {
        handleSelectValue(items[activeIndex].value)
      }
      return
    }

    if (event.key === 'Escape') {
      event.preventDefault()
      event.stopPropagation()
      closeMenu(true)
      return
    }

    if (event.key === 'Tab') {
      // Because the popup is portaled to document.body, native Tab from the
      // search input would leave the logical filter-bar order (or drop focus
      // to document.body on unmount). Explicitly close and move focus to the
      // adjacent tabbable control relative to the trigger without trapping.
      event.preventDefault()
      event.stopPropagation()
      const triggerEl = triggerRef.current
      const adjacent = triggerEl
        ? findAdjacentTabbableElement(triggerEl, panelRef.current, event.shiftKey ? 'prev' : 'next')
        : null
      closeMenu(false)
      if (adjacent) {
        adjacent.focus()
      } else {
        triggerEl?.focus({ preventScroll: true })
      }
    }
  }

  const activeOptionId =
    isOpen && activeIndex >= 0 && activeIndex < groupedResult.flatItems.length
      ? `${instanceId}-opt-${activeIndex}`
      : undefined

  const allItemIndex = indexByValue.get('')
  const showAllOption = allItemIndex !== undefined

  return (
    <div className="relative inline-block">
      <button
        ref={triggerRef}
        type="button"
        aria-label={ariaLabel}
        aria-expanded={isOpen}
        aria-controls={listboxId}
        aria-haspopup="listbox"
        onClick={handleTriggerClick}
        onKeyDown={handleTriggerKeyDown}
        className="relative inline-flex items-center justify-between gap-2 min-w-[168px] max-w-[260px] pl-2.5 pr-7 py-1.5 border border-gray-300 rounded-md text-sm text-gray-800 bg-white text-left transition hover:border-gray-400 focus:outline-none focus:border-[#0a2f9c] focus:ring-2 focus:ring-[#0a2f9c]/20"
      >
        <span className="truncate">{displayLabel}</span>
        <svg
          aria-hidden="true"
          className={`pointer-events-none absolute right-2 top-1/2 -translate-y-1/2 w-3 h-3 text-gray-400 transition-transform ${isOpen ? 'rotate-180 text-[#0a2f9c]' : ''}`}
          fill="none"
          stroke="currentColor"
          viewBox="0 0 24 24"
        >
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M6 9l6 6 6-6" />
        </svg>
      </button>

      {isOpen &&
        position &&
        createPortal(
          <div
            ref={panelRef}
            data-placement={position.placement}
            onClick={(e) => e.stopPropagation()}
            style={{
              position: 'fixed',
              top: `${position.top}px`,
              left: `${position.left}px`,
              width: `${position.width}px`,
              maxHeight: `${position.maxHeight}px`,
            }}
            className="z-40 flex flex-col rounded-md border border-gray-300 bg-white shadow-lg overflow-hidden"
          >
            <div className="p-2 border-b border-gray-200 bg-gray-50 shrink-0">
              <input
                ref={searchInputRef}
                id={searchInputId}
                type="text"
                role="combobox"
                aria-expanded={isOpen}
                aria-haspopup="listbox"
                aria-autocomplete="list"
                value={searchQuery}
                onChange={(e) => handleSearchChange(e.target.value)}
                onKeyDown={handleSearchKeyDown}
                placeholder="Search section..."
                aria-label="Search sections"
                aria-controls={listboxId}
                aria-activedescendant={activeOptionId}
                autoComplete="off"
                className="w-full rounded border border-gray-300 bg-white px-2.5 py-1.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:border-[#0a2f9c] focus:ring-2 focus:ring-[#0a2f9c]/20"
              />
            </div>

            <div
              id={listboxId}
              role="listbox"
              aria-label={ariaLabel}
              className="flex-1 min-h-0 overflow-y-auto py-1"
            >
              {showAllOption && (
                <button
                  ref={(el) => {
                    if (el) optionRefs.current.set(allItemIndex, el)
                    else optionRefs.current.delete(allItemIndex)
                  }}
                  id={`${instanceId}-opt-${allItemIndex}`}
                  type="button"
                  role="option"
                  tabIndex={-1}
                  aria-selected={value === ''}
                  onMouseEnter={() => setActiveIndex(allItemIndex)}
                  onClick={(e) => {
                    e.stopPropagation()
                    handleSelectValue('')
                  }}
                  className={`w-full flex items-center justify-between px-3 py-1.5 text-left text-sm transition ${
                    activeIndex === allItemIndex
                      ? 'bg-blue-50 text-[#0a2f9c]'
                      : value === ''
                        ? 'bg-blue-50/60 text-[#0a2f9c] font-medium'
                        : 'text-gray-800 hover:bg-gray-100'
                  }`}
                >
                  <span>All sections</span>
                  {value === '' && (
                    <span aria-hidden="true" className="text-xs font-semibold text-[#0a2f9c]">
                      ✓
                    </span>
                  )}
                </button>
              )}

              {groupedResult.groups.map((group) => {
                const groupHeadingId = `${instanceId}-group-${group.yearLevel}`
                return (
                  <div
                    key={group.yearLevel}
                    role="group"
                    aria-labelledby={groupHeadingId}
                    className="mt-1 first:mt-0"
                  >
                    <div
                      id={groupHeadingId}
                      className="px-3 py-1 text-[11px] font-semibold uppercase tracking-wider text-gray-500 bg-gray-50 border-y border-gray-100"
                    >
                      {group.label}
                    </div>
                    {group.options.map((opt) => {
                      const itemIdx = indexByValue.get(opt.value) ?? -1
                      const isSelected = opt.value === value
                      const isActive = activeIndex === itemIdx
                      return (
                        <button
                          key={opt.value}
                          ref={(el) => {
                            if (el && itemIdx >= 0) optionRefs.current.set(itemIdx, el)
                            else if (itemIdx >= 0) optionRefs.current.delete(itemIdx)
                          }}
                          id={itemIdx >= 0 ? `${instanceId}-opt-${itemIdx}` : undefined}
                          type="button"
                          role="option"
                          tabIndex={-1}
                          aria-selected={isSelected}
                          onMouseEnter={() => {
                            if (itemIdx >= 0) setActiveIndex(itemIdx)
                          }}
                          onClick={(e) => {
                            e.stopPropagation()
                            handleSelectValue(opt.value)
                          }}
                          className={`w-full flex items-center justify-between gap-2 px-3 py-1.5 text-left text-sm transition ${
                            isActive
                              ? 'bg-blue-50 text-[#0a2f9c]'
                              : isSelected
                                ? 'bg-blue-50/60 text-[#0a2f9c] font-medium'
                                : 'text-gray-800 hover:bg-gray-100'
                          }`}
                        >
                          <span className="truncate">{opt.label}</span>
                          {isSelected && (
                            <span aria-hidden="true" className="shrink-0 text-xs font-semibold text-[#0a2f9c]">
                              ✓
                            </span>
                          )}
                        </button>
                      )
                    })}
                  </div>
                )
              })}

              {groupedResult.flatItems.length === 0 && (
                <div role="status" className="px-3 py-4 text-center text-xs text-gray-500">
                  No sections match &ldquo;{searchQuery.trim()}&rdquo;.
                </div>
              )}
            </div>
          </div>,
          document.body,
        )}
    </div>
  )
}
