import { Globe, Settings } from 'lucide-react'
import { NexoLogo } from './MarcaCorporativa'

export function LoginIllustration() {
  return (
    <div className="login-art">
      <svg
        viewBox="0 0 520 428"
        fill="none"
        role="img"
        aria-label="Atendente com ícones do WhatsApp, Instagram, site e Facebook"
      >
        <defs>
          <linearGradient id="nx-halo" x2=".8" y2="1">
            <stop stopColor="#e7fff5" />
            <stop offset="1" stopColor="#8ae1c2" />
          </linearGradient>
          <linearGradient id="nx-shirt" x2=".85" y2=".85">
            <stop stopColor="#24e5a5" />
            <stop offset="1" stopColor="#009865" />
          </linearGradient>
          <linearGradient id="nx-monitor" x2=".27" y2="1">
            <stop stopColor="#275265" />
            <stop offset="1" stopColor="#102335" />
          </linearGradient>
          <linearGradient id="nx-skin" x2=".6" y2="1">
            <stop stopColor="#ffd195" />
            <stop offset="1" stopColor="#f59668" />
          </linearGradient>
          <radialGradient id="nx-instagram" cx="20%" cy="100%" r="115%">
            <stop stopColor="#ffdc80" />
            <stop offset=".26" stopColor="#fc8a24" />
            <stop offset=".55" stopColor="#f72558" />
            <stop offset=".8" stopColor="#c026aa" />
            <stop offset="1" stopColor="#5947db" />
          </radialGradient>
        </defs>
        <path
          fill="url(#nx-halo)"
          d="M83 394C27 315 12 226 54 140 95 54 216 10 317 36c106 28 185 112 182 224-1 48-19 102-53 134Z"
        />
        <g stroke="#fff" strokeWidth="3" strokeDasharray="5 10" strokeLinecap="round">
          <path d="M71 208Q65 78 236 51T452 174Q468 239 415 254" />
          <path d="M149 106Q160 188 280 176T399 91" />
        </g>
        <Settings x="369" y="132" width="113" height="113" color="#56cda6" strokeWidth="2.3" />
        <Settings x="190" y="114" width="70" height="70" color="#81dabb" strokeWidth="2.1" />
        {[
          {
            x: 52,
            y: 132,
            color: '#25D366',
            src: new URL('../whatsapp.svg', import.meta.url).href,
            angle: -7,
          },
          {
            x: 122,
            y: 48,
            color: 'url(#nx-instagram)',
            src: new URL('../instagram.svg', import.meta.url).href,
            angle: -5,
          },
          { x: 235, y: 6, color: '#008760', src: '', angle: 4 },
          {
            x: 371,
            y: 48,
            color: '#0866ff',
            src: new URL('../facebook.svg', import.meta.url).href,
            angle: 7,
          },
        ].map(({ x, y, src, angle, color }) => (
          <g key={x} transform={'translate(' + x + ' ' + y + ') rotate(' + angle + ' 33 33)'}>
            <rect width="66" height="66" y="5" rx="15" fill="#006f58" opacity=".15" />
            <rect width="66" height="66" rx="15" fill={color} />
            {src ? (
              <image
                x="11"
                y="11"
                width="44"
                height="44"
                href={src}
                style={{ filter: 'brightness(0) invert(1)' }}
              />
            ) : (
              <Globe x="13" y="13" width="40" height="40" strokeWidth="1.7" color="white" />
            )}
          </g>
        ))}
        {/* Camisa e braço ao fundo */}
        <path
          fill="url(#nx-shirt)"
          d="M322 206Q289 211 272 230C252 252 278 283 296 327L316 400H449Q496 387 487 329C479 278 448 212 399 202Q368 195 322 206"
        />
        <path fill="#087c63" d="M281 255Q290 267 303 315L331 394H291L265 320Z" />
        <path fill="url(#nx-skin)" d="M219 328L277 315L301 360L199 366Z" />
        {/* Rosto, cabelo e headset */}
        <path
          fill="url(#nx-skin)"
          d="M304 121L287 159Q283 165 294 167L293 184Q292 199 311 198L323 197L325 212Q350 245 379 204L360 157L362 111Z"
        />
        <path fill="#de7556" d="M322 197Q340 194 348 178Q345 196 324 205Z" />
        <path
          fill="url(#nx-monitor)"
          d="M347 154C335 145 341 129 323 127C300 124 265 119 277 86Q279 79 286 86C310 101 334 77 359 103C389 103 391 146 366 169L352 168Z"
        />
        <path
          d="M302 141L310 140M308 149V152M294 177Q300 180 306 175"
          stroke="#47372f"
          strokeWidth="2.8"
          strokeLinecap="round"
        />
        <path d="M312 94Q359 81 361 146" stroke="#123d42" strokeWidth="12" strokeLinecap="round" />
        <path d="M311 90Q361 79 365 144" stroke="#03b87e" strokeWidth="6" strokeLinecap="round" />
        <rect x="340" y="133" width="33" height="47" rx="16" fill="#103c42" />
        <rect x="348" y="134" width="28" height="44" rx="14" fill="#01be84" />
        <rect x="355" y="141" width="15" height="30" rx="8" fill="#00775d" />
        <path d="M354 169Q348 187 304 186" stroke="#0b3640" strokeWidth="4" strokeLinecap="round" />
        <rect x="291" y="182" width="20" height="8" rx="4" fill="#123d42" />
        {/* Manga, mão e teclado */}
        <path
          d="M390 253Q417 298 433 344Q441 375 413 385"
          stroke="#008561"
          strokeWidth="4"
          strokeLinecap="round"
        />
        <path
          fill="url(#nx-skin)"
          d="M429 335C402 381 327 339 298 344Q283 345 264 356L231 377Q223 387 237 387L263 375L256 384Q254 393 266 390L293 373Q311 368 361 394L450 399Q460 369 429 335"
        />
        <rect x="184" y="388" width="169" height="10" rx="5" fill="#243f4e" />
        <path
          fill="url(#nx-monitor)"
          stroke="#e1fff3"
          strokeWidth="3"
          d="M23 217Q21 207 32 207L245 220Q254 221 255 231L276 352Q278 362 268 362L57 357Q49 357 48 347Z"
        />
        <path
          d="M47 217L239 229Q246 229 247 236L262 328"
          stroke="#a4ddd2"
          strokeWidth="2"
          strokeLinecap="round"
        />
        <path
          d="M125 394L118 327Q117 320 126 320H158Q164 320 166 329L189 394"
          fill="#173446"
          stroke="#cfefe6"
          strokeWidth="2"
        />
        <rect x="99" y="389" width="121" height="9" rx="4" fill="#183746" />
        <path
          d="M20 398H501Q507 398 505 405L501 417Q500 421 494 421H30Q23 421 22 416L17 404Q16 398 20 398"
          fill="#0d232e"
        />
        <path d="M21 398H501" stroke="#5a9c94" strokeWidth="3" strokeLinecap="round" />
      </svg>
      <NexoLogo size={20} />
    </div>
  )
}
