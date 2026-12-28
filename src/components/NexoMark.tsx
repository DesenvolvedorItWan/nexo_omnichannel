const channels = { web: 'chat', whatsapp: 'wa', instagram: 'ig', messenger: 'messenger', email: 'email', telegram: 'telegram', phone: 'phone', sms: 'sms' }

export function NexoMark({ wordmark = false }: { wordmark?: boolean }) {
  return (
    <svg
      className={wordmark ? 'nx-mark nx-menu-brand' : 'nx-mark'}
      width={wordmark ? 120 : 58}
      height={wordmark ? 39 : 58}
      viewBox={wordmark ? '-14 -14 772 248' : '-14 -14 248 248'}
      role={wordmark ? 'img' : undefined}
      aria-label={wordmark ? 'NEXO' : undefined}
      aria-hidden={wordmark ? undefined : true}
    >
      {[0,1,2,3].map(lane => (
        <g key={lane} className={`nx-spinner nx-band-${lane}`}>
          <path className="nx-tail" pathLength="100" d="M204 110C204 42 151 -1 78 12"/>
          <circle className="nx-head" cx="110" cy="110" r="11"/>
        </g>
      ))}
      {Object.entries(channels).map(([name, id]) => (
        <g key={name} className={`nx-channel nx-${name}`}><use href={`#nx-${id}`}/></g>
      ))}
      {wordmark && <use href="#nx-word" />}
    </svg>
  )
}
