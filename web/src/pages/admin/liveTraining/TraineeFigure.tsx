import clsx from 'clsx'

export type Gender = 'male' | 'female' | null

/**
 * The figures of the live board, drawn once and used for every seat: a man in a white thobe and ghutra with its agal, a
 * woman in a black abaya and shayla, and a plain figure when the staff record does not say. Each is shaded as a small
 * statue (light from the upper left, a soft shadow on the ground) so a filled seat reads as a person, not as a dot.
 * Rendered once per board; a seat points at its figure with <use>.
 */
export function FigureDefs() {
  return (
    <svg aria-hidden width="0" height="0" className="pointer-events-none absolute" focusable="false">
      <defs>
        <radialGradient id="lt-skin" cx="38%" cy="32%" r="75%"><stop offset="0" stopColor="#f7d9b6" /><stop offset=".6" stopColor="#e2b385" /><stop offset="1" stopColor="#b98052" /></radialGradient>
        <radialGradient id="lt-ground" cx="50%" cy="50%" r="50%"><stop offset="0" stopColor="#21101a" stopOpacity=".32" /><stop offset="1" stopColor="#21101a" stopOpacity="0" /></radialGradient>
        <linearGradient id="lt-thobe" x1="0" y1="0" x2="1" y2=".35"><stop offset="0" stopColor="#ffffff" /><stop offset=".55" stopColor="#f3efe6" /><stop offset="1" stopColor="#c9c1b0" /></linearGradient>
        <linearGradient id="lt-ghutra" x1="0" y1="0" x2="1" y2=".5"><stop offset="0" stopColor="#ffffff" /><stop offset=".6" stopColor="#f1ede4" /><stop offset="1" stopColor="#bdb5a4" /></linearGradient>
        <linearGradient id="lt-abaya" x1="0" y1="0" x2="1" y2=".35"><stop offset="0" stopColor="#4b4452" /><stop offset=".5" stopColor="#221e27" /><stop offset="1" stopColor="#0d0b10" /></linearGradient>
        <radialGradient id="lt-shayla" cx="32%" cy="22%" r="85%"><stop offset="0" stopColor="#5a5262" /><stop offset=".5" stopColor="#26222c" /><stop offset="1" stopColor="#0e0c12" /></radialGradient>
        <linearGradient id="lt-robe" x1="0" y1="0" x2="1" y2=".35"><stop offset="0" stopColor="#b9aeb3" /><stop offset=".55" stopColor="#8c8087" /><stop offset="1" stopColor="#5e545b" /></linearGradient>
        <radialGradient id="lt-hair" cx="35%" cy="25%" r="80%"><stop offset="0" stopColor="#6b5f66" /><stop offset="1" stopColor="#2f272c" /></radialGradient>
      </defs>

      <symbol id="lt-fig-male" viewBox="0 0 48 56">
        <ellipse cx="24" cy="52.5" rx="17" ry="3.2" fill="url(#lt-ground)" />
        {/* the ghutra falling behind the shoulders */}
        <path d="M9.5 23C9.5 8 38.5 8 38.5 23l3.2 19.5C36 38 12 38 6.3 42.5Z" fill="url(#lt-ghutra)" />
        {/* the thobe */}
        <path d="M5.5 52.5C5.5 39.5 13.5 34 24 34s18.5 5.500 18.500 18.500Z" fill="url(#lt-thobe)" />
        <path d="M20.200 34.600 24 39.800l3.800-5.200" fill="none" stroke="#b9b09d" strokeWidth="1" strokeLinecap="round" strokeLinejoin="round" />
        <path d="M24 39.800V46" stroke="#cfc7b6" strokeWidth=".9" strokeLinecap="round" />
        {/* the face, and the ghutra over the brow */}
        <ellipse cx="24" cy="23.200" rx="8.400" ry="9.600" fill="url(#lt-skin)" />
        <path d="M12 21.500C12.500 8.500 35.500 8.500 36 21.500 31.500 16.300 16.500 16.300 12 21.500Z" fill="url(#lt-ghutra)" />
        <path d="M13.600 15.400C18.300 11.500 29.700 11.500 34.400 15.400" fill="none" stroke="#17151a" strokeWidth="2.300" strokeLinecap="round" />
        <path d="M12.900 18.300C18 14.500 30 14.500 35.100 18.300" fill="none" stroke="#17151a" strokeWidth="1.900" strokeLinecap="round" />
        <circle cx="20.600" cy="23.600" r=".95" fill="#3b2a20" /><circle cx="27.400" cy="23.600" r=".95" fill="#3b2a20" />
        <path d="M21.200 28.300c1.700 1.200 3.900 1.200 5.600 0" fill="none" stroke="#a66f4c" strokeWidth=".9" strokeLinecap="round" />
        <ellipse cx="18" cy="12.500" rx="4.200" ry="1.900" fill="#fff" opacity=".55" transform="rotate(-24 18 12.500)" />
      </symbol>

      <symbol id="lt-fig-female" viewBox="0 0 48 56">
        <ellipse cx="24" cy="52.500" rx="17" ry="3.200" fill="url(#lt-ground)" />
        {/* the abaya */}
        <path d="M5.500 52.500C5.500 40 13.500 35 24 35s18.500 5 18.500 17.500Z" fill="url(#lt-abaya)" />
        {/* the shayla around the head, falling on the shoulders */}
        <path d="M9.300 24.500C9.300 7 38.700 7 38.700 24.500c0 7.500 3.300 12.500 4.800 19C36.500 38.700 11.500 38.700 4.500 43.500 6 37 9.300 32 9.300 24.500Z" fill="url(#lt-shayla)" />
        <ellipse cx="24" cy="23.800" rx="7.300" ry="8.900" fill="url(#lt-skin)" />
        <path d="M16.300 22.300C17 12.500 31 12.500 31.700 22.300 28.500 16.800 19.500 16.800 16.300 22.300Z" fill="#17141b" opacity=".92" />
        <path d="M16.700 26.500c1.300 6.300 13.300 6.300 14.600 0" fill="none" stroke="#fff" strokeOpacity=".16" strokeWidth=".9" strokeLinecap="round" />
        <circle cx="20.800" cy="24.400" r=".95" fill="#3b2a20" /><circle cx="27.200" cy="24.400" r=".95" fill="#3b2a20" />
        <path d="M21.500 28.900c1.500 1.100 3.500 1.100 5 0" fill="none" stroke="#b0705a" strokeWidth=".9" strokeLinecap="round" />
        {/* a line of gold down the abaya */}
        <path d="M24 37.500V52" stroke="#d9be86" strokeOpacity=".75" strokeWidth=".9" strokeLinecap="round" />
        <ellipse cx="17.500" cy="12.300" rx="4.200" ry="1.800" fill="#fff" opacity=".22" transform="rotate(-26 17.500 12.300)" />
      </symbol>

      <symbol id="lt-fig-person" viewBox="0 0 48 56">
        <ellipse cx="24" cy="52.500" rx="17" ry="3.200" fill="url(#lt-ground)" />
        <path d="M5.500 52.500C5.500 40 13.500 35 24 35s18.500 5 18.500 17.500Z" fill="url(#lt-robe)" />
        <ellipse cx="24" cy="22.500" rx="9" ry="10" fill="url(#lt-skin)" />
        <path d="M14.600 20.500C14.800 8.500 33.200 8.500 33.400 20.500 30 15.300 18 15.300 14.600 20.500Z" fill="url(#lt-hair)" />
        <circle cx="20.600" cy="23.600" r=".95" fill="#3b2a20" /><circle cx="27.400" cy="23.600" r=".95" fill="#3b2a20" />
        <ellipse cx="18.500" cy="12.800" rx="3.800" ry="1.600" fill="#fff" opacity=".3" transform="rotate(-24 18.500 12.800)" />
      </symbol>
    </svg>
  )
}

const SYMBOL: Record<'male' | 'female' | 'person', string> = { male: '#lt-fig-male', female: '#lt-fig-female', person: '#lt-fig-person' }

/**
 * One trainee who is in the room. A late arrival carries an amber mark; somebody who has just come in drops into the
 * seat once. The name is the tooltip (the box itself is read out by its own label).
 */
export function TraineeFigure({ gender, late, fresh, name, size = 32 }: { gender: Gender | undefined; late?: boolean; fresh?: boolean; name?: string; size?: number }) {
  return (
    <span title={name} className={clsx('relative inline-block shrink-0', fresh && 'motion-safe:animate-[lt-seat_.7s_cubic-bezier(.2,1.5,.4,1)_both]')} style={{ width: size, height: Math.round(size * 56 / 48) }}>
      <svg viewBox="0 0 48 56" width="100%" height="100%" aria-hidden focusable="false"><use href={SYMBOL[gender ?? 'person']} /></svg>
      {fresh && <span aria-hidden className="absolute inset-x-0.5 bottom-0 h-1 rounded-full bg-emerald-400/80 blur-[1px]" />}
      {late && <span aria-hidden className="absolute -end-0.5 top-0 size-2 rounded-full bg-amber-500 ring-2 ring-white" />}
    </span>
  )
}
