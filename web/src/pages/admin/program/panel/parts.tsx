import clsx from 'clsx'
import { Loader2, Search, X } from 'lucide-react'
import type { ButtonHTMLAttributes, ReactNode } from 'react'

/** The heading of a block of the panel, with what stands beside it (a count, a filter). */
export function PaneHeading({ children, aside }: { children: ReactNode; aside?: ReactNode }) {
  return (
    <div className="mb-2.5 flex flex-wrap items-center justify-between gap-2">
      <h3 className="text-sm font-extrabold text-navy-900">{children}</h3>
      {aside}
    </div>
  )
}

/** The search box of a block: it says it is searching, and one press empties it. */
export function SearchBox({ value, onChange, placeholder, busy, clearLabel, autoFocus }: { value: string; onChange: (v: string) => void; placeholder: string; busy?: boolean; clearLabel: string; autoFocus?: boolean }) {
  return (
    <label className="relative block">
      <Search className="pointer-events-none absolute start-3.5 top-1/2 size-4 -translate-y-1/2 text-slate-400" />
      <input className="input h-12 ps-10 pe-11" value={value} onChange={(e) => onChange(e.target.value)} placeholder={placeholder} aria-label={placeholder} autoFocus={autoFocus} autoComplete="off" enterKeyHint="search" />
      <span className="absolute end-1.5 top-1/2 grid size-9 -translate-y-1/2 place-items-center">
        {busy ? <Loader2 className="size-4 animate-spin text-gold-600" aria-hidden /> : value && (
          <button type="button" onClick={() => onChange('')} aria-label={clearLabel} className="grid size-9 place-items-center rounded-full text-slate-400 hover:bg-navy-100/60 hover:text-navy-900"><X className="size-4" /></button>
        )}
      </span>
    </label>
  )
}

/** A round button of a row that is only an icon; its name is read out and shown on hover. */
export function RowButton({ label, danger, busy, children, className, ...rest }: ButtonHTMLAttributes<HTMLButtonElement> & { label: string; danger?: boolean; busy?: boolean }) {
  return (
    <button type="button" aria-label={label} title={label} disabled={busy || rest.disabled} {...rest}
      className={clsx('grid size-10 shrink-0 place-items-center rounded-full text-slate-500 transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gold-500 disabled:opacity-50',
        danger ? 'hover:bg-red-50 hover:text-danger' : 'hover:bg-navy-100/70 hover:text-navy-900', className)}>
      {busy ? <Loader2 className="size-4 animate-spin" /> : children}
    </button>
  )
}

/** A list of the panel: white, rounded, its rows divided by a hairline. */
export function Rows({ children, className }: { children: ReactNode; className?: string }) {
  return <ul className={clsx('divide-y divide-navy-50 overflow-hidden rounded-2xl bg-white ring-1 ring-navy-100', className)}>{children}</ul>
}

/** What a block says when it has nothing to show: what is missing, and what to do about it. */
export function Nothing({ icon, title, hint, action }: { icon: ReactNode; title: ReactNode; hint?: ReactNode; action?: ReactNode }) {
  return (
    <div className="rounded-2xl border border-dashed border-navy-100 bg-white/70 px-5 py-7 text-center">
      <span className="mx-auto grid size-11 place-items-center rounded-2xl bg-navy-50 text-navy-700">{icon}</span>
      <p className="mt-3 text-sm font-bold text-navy-900">{title}</p>
      {hint && <p className="mx-auto mt-1 max-w-sm text-xs leading-6 text-slate-500">{hint}</p>}
      {action && <div className="mt-3">{action}</div>}
    </div>
  )
}
