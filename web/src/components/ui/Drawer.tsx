import clsx from 'clsx'
import { useEffect, useRef, type ReactNode } from 'react'
import { createPortal } from 'react-dom'

/**
 * A window that opens from the end side of the screen (the left in Arabic) over the page it belongs to, which stays
 * where it was underneath. For work on one row of a list: the list is still there when the window closes.
 *
 * It keeps the keyboard inside while it is open, closes on Escape and on a press outside, gives the focus back to what
 * opened it, and stays under the app's confirmation windows, which are answered first.
 */
export function Drawer({ open, onClose, labelledBy, children, className }: { open: boolean; onClose: () => void; labelledBy: string; children: ReactNode; className?: string }) {
  const panel = useRef<HTMLElement>(null)
  // Callers pass a new onClose on every render; the effect must not run again (and take the focus back) while someone types.
  const close = useRef(onClose)
  useEffect(() => { close.current = onClose })

  useEffect(() => {
    if (!open) return
    const before = document.activeElement as HTMLElement | null
    const focusables = () => Array.from(panel.current?.querySelectorAll<HTMLElement>('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])') ?? [])
    const onKey = (e: KeyboardEvent) => {
      const at = document.activeElement
      // The button just pressed may be gone (the row it stood in moved to another list): the focus is then nowhere, and still ours.
      const nowhere = !at || at === document.body
      // A window opened on top of this one (a confirmation) has the keyboard: it answers Escape and Tab itself.
      if (!nowhere && !panel.current?.contains(at)) return
      if (e.key === 'Escape') { close.current(); return }
      if (e.key !== 'Tab') return
      const items = focusables()
      if (!items.length) return
      const first = items[0]
      const last = items[items.length - 1]
      if (nowhere) { e.preventDefault(); (e.shiftKey ? last : first).focus(); return }
      if (e.shiftKey && (document.activeElement === first || document.activeElement === panel.current)) { e.preventDefault(); last.focus() }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus() }
    }
    const scroll = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    window.addEventListener('keydown', onKey)
    panel.current?.focus()
    return () => {
      window.removeEventListener('keydown', onKey)
      document.body.style.overflow = scroll
      if (before?.isConnected) before.focus()
    }
  }, [open])

  if (!open) return null
  return createPortal(
    <div className="fixed inset-0 z-[45]">
      <div className="side-sheet-scrim absolute inset-0 bg-navy-950/45 backdrop-blur-[2px]" onClick={onClose} aria-hidden />
      <aside ref={panel} tabIndex={-1} role="dialog" aria-modal="true" aria-labelledby={labelledBy}
        className={clsx('side-sheet absolute inset-y-0 end-0 flex w-full flex-col overflow-hidden bg-ivory shadow-2xl outline-none sm:rounded-s-[1.75rem]', className ?? 'max-w-xl')}>
        {children}
      </aside>
    </div>,
    document.body,
  )
}
