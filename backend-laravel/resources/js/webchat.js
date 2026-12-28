// NEXO Webchat. SVGs from Lucide (ISC, see /nexo-icons.txt).
;(async () => {
    const script = document.currentScript
    const preview = script.hasAttribute('data-preview')
    const origin = preview ? 'https://preview.invalid' : new URL(script.src).origin
    const [unit, channel] = script.dataset.widget?.split('.') || [script.dataset.unit, script.dataset.channel]
    if (!unit || !channel || document.getElementById('nexo-webchat')) return
    const endpoint = origin + '/nexo/chat/' + encodeURIComponent(channel) + '?u=' + encodeURIComponent(unit)
    let options = {}
    if (preview) options = JSON.parse(script.dataset.preview)
    else {
        try {
            const r = await fetch(endpoint, {
                method: 'POST',
                credentials: 'omit',
                cache: 'no-store',
                headers: { 'Content-Type': 'application/json' },
                body: '{"widget":true}',
                signal: AbortSignal.timeout(12000),
            })
            if (!r.ok) throw new Error()
            options = (await r.json()).config || {}
        } catch {
            if (script.dataset.widget) return
        }
    }
    if (document.getElementById('nexo-webchat')) return
    const {
        title = 'Atendimento',
        color = '',
        position = 'right',
        session: mode = 'tab',
        size = 56,
        offset = 16,
    } = { ...script.dataset, ...options }
    const path = preview ? options.previewPath : location.pathname
    const project = options.pages?.find((p) => p.path === path)?.project || ''
    const format = (value) =>
        String(value || '').replaceAll('{empreendimento}', project || 'nossos empreendimentos')
    const welcome = format(
        options.working === false && options.offline
            ? options.offline
            : (options.welcome ?? script.dataset.welcome ?? 'Olá! Como podemos ajudar?'),
    )
    const key = 'nexo:' + endpoint
    const host = document.createElement('div')
    host.id = 'nexo-webchat'
    const root = host.attachShadow({ mode: preview ? 'open' : 'closed' })
    root.innerHTML = `<style>
 :host{position:fixed;z-index:2147483000;right:16px;bottom:max(16px,env(safe-area-inset-bottom));color:#172f35;font:14px/1.5 "Segoe UI",system-ui,sans-serif;--brand:#00694e;--ink:white;color-scheme:light}
 *{box-sizing:border-box} [hidden]{display:none!important}
 button,input,textarea{font:inherit;color:inherit}
 button{display:inline-flex;align-items:center;justify-content:center;gap:8px;background:transparent;border:0;border-radius:10px;min-width:40px;min-height:40px;cursor:pointer}
 button:hover{background:#01755110}button:disabled{opacity:.55;cursor:wait}
 :focus-visible{outline:3px solid #269de4;outline-offset:-3px}
 #open,button[type=submit]{background:var(--brand);color:var(--ink)}
 #open{border-radius:26px;min-height:50px;padding:0 20px;box-shadow:0 5px 18px #102e2b33;font-weight:600}
 section{width:min(382px,calc(100vw - 32px));height:min(568px,calc(100vh - 48px));height:min(568px,calc(100dvh - 48px));display:flex;flex-direction:column;border-radius:18px;overflow:hidden;background:white;box-shadow:0 12px 54px #122e2433;border:1px solid #ceddd7}
 header,footer{display:flex;align-items:center;padding:12px;gap:6px}header{background:var(--brand);color:var(--ink);padding-left:18px}header div{flex:1;min-width:0}header b{font-size:16px;display:block;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}header small{display:flex;align-items:center;gap:6px}header small:before{content:'';width:7px;height:7px;background:currentColor;border-radius:50%}header button:hover{background:#ffffff26}
 main{overflow:auto;overscroll-behavior:contain;flex:1;background:#f3f7f6;padding:16px}
 article{white-space:pre-wrap;overflow-wrap:anywhere;padding:10px 14px;background:white;border:1px solid #dde9e4;border-radius:4px 15px 15px;width:fit-content;max-width:90%;margin-bottom:10px}
 article.mine{margin-left:auto;border-radius:15px 4px 15px 15px;background:color-mix(in srgb,var(--brand) 10%,white)}
 article small{display:block;font-size:11px;color:#50676a;margin-top:5px;text-align:right}
 img,audio,video,a{display:block;max-width:100%;margin-top:6px}a{color:#005e50}
 textarea,input{border:1px solid #cbdad8;padding:10px;min-width:0;resize:none;border-radius:10px;font-size:16px}
 textarea{flex:1;line-height:20px}input[name=name]{width:calc(100% - 24px);margin:12px 12px 0}
 [role=status]:not(:empty){display:block;padding:0 15px 10px;color:#6e4204;overflow-wrap:anywhere}
 #selected{display:flex;align-items:center;justify-content:space-between;word-break:break-all;margin:0 12px}
 </style>
 <button id="open" aria-expanded="false" aria-controls="chat"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-messages-square" aria-hidden="true"><path d="M14 9a2 2 0 0 1-2 2H6l-4 4V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2z"></path><path d="M18 9h2a2 2 0 0 1 2 2v11l-4-4h-6a2 2 0 0 1-2-2v-1"></path></svg><span></span></button>
 <section hidden id="chat" aria-labelledby="title" role="region">
 <header><div><b id="title"></b><small id="connection">Conectando</small></div>
 <button id="forget" title="Esquecer conversa neste navegador" aria-label="Esquecer conversa neste navegador"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-log-out" aria-hidden="true"><path d="m16 17 5-5-5-5"></path><path d="M21 12H9"></path><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path></svg></button>
 <button id="close" aria-label="Fechar atendimento"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-x" aria-hidden="true"><path d="M18 6 6 18"></path><path d="m6 6 12 12"></path></svg></button></header>
 <main role="log" aria-live="polite" aria-label="Mensagens" tabindex="0"></main>
 <form><input name="name" maxlength="80" placeholder="Seu nome (opcional)" aria-label="Seu nome">
 <div id="selected" hidden><span></span><button type="button" aria-label="Remover anexo"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-trash2 lucide-trash-2" aria-hidden="true"><path d="M3 6h18"></path><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"></path><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"></path><line x1="10" x2="10" y1="11" y2="17"></line><line x1="14" x2="14" y1="11" y2="17"></line></svg></button></div>
 <footer><button type="button" id="attach" aria-label="Anexar arquivo" title="Anexar arquivo"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-paperclip" aria-hidden="true"><path d="M13.234 20.252 21 12.3"></path><path d="m16 6-8.414 8.586a2 2 0 0 0 0 2.828 2 2 0 0 0 2.828 0l8.414-8.586a4 4 0 0 0 0-5.656 4 4 0 0 0-5.656 0l-8.415 8.585a6 6 0 1 0 8.486 8.486"></path></svg></button>
 <input hidden type="file" accept="image/png,image/jpeg,image/webp,application/pdf,audio/mpeg,audio/ogg,audio/mp4,video/mp4">
 <textarea rows="1" maxlength="3000" aria-label="Mensagem" placeholder="Escreva uma mensagem"></textarea>
 <button type="submit" aria-label="Enviar mensagem"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-send" aria-hidden="true"><path d="M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z"></path><path d="m21.854 2.147-10.94 10.939"></path></svg></button></footer>
 <small role="status"></small></form></section>`
    if (/^#[a-f0-9]{6}$/i.test(color)) {
        host.style.setProperty('--brand', color)
        const [r, g, b] = color
            .slice(1)
            .match(/../g)
            .map((x) => parseInt(x, 16) / 255)
            .map((x) => (x <= 0.04045 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4))
        host.style.setProperty('--ink', r * 0.2126 + g * 0.7152 + b * 0.0722 > 0.179 ? '#000' : '#fff')
    }
    if (position === 'left') {
        host.style.left = '16px'
        host.style.right = 'auto'
    }
    if (document.body) document.body.append(host)
    else document.addEventListener('DOMContentLoaded', () => document.body.append(host), { once: true })
    const el = (s) => root.querySelector(s),
        log = el('main'),
        panel = el('section'),
        form = el('form'),
        text = el('textarea'),
        file = el('[type=file]'),
        status = el('[role=status]'),
        connection = el('#connection'),
        open = el('#open'),
        name = el('[name=name]')
    el('#title').textContent = title.slice(0, 56)
    el('#open span').textContent = (options.label || title).slice(0, 56)
    open.setAttribute('aria-label', 'Abrir conversa · ' + title)
    const compact = ['circle', 'square'].includes(options.shape)
    el('#open span').hidden = compact
    const icon = el('#open svg')
    if (options.icon === 'home')
        icon.innerHTML = '<path d="m3 10 9-8 9 8v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM9 22V12h6v10"/>'
    if (options.icon === 'headset')
        icon.innerHTML =
            '<path d="M3 14v-3a9 9 0 0 1 18 0v7a4 4 0 0 1-4 4h-5"/><rect x="3" y="11" width="5" height="8" rx="2"/><rect x="16" y="11" width="5" height="8" rx="2"/>'
    const margin = Math.min(offset, Math.max(6, (window.innerWidth - 290) / 2))
    host.style[position === 'left' ? 'left' : 'right'] = margin + 'px'
    host.style.bottom = 'max(' + margin + 'px,env(safe-area-inset-bottom))'
    host.style.fontFamily =
        { system: 'system-ui,sans-serif', rounded: '"Trebuchet MS",sans-serif', serif: 'Georgia,serif' }[
            options.font
        ] || '"Segoe UI",system-ui,sans-serif'
    panel.style.width = 'min(' + (options.width || 382) + 'px,calc(100vw - ' + margin * 2 + 'px))'
    panel.style.height = 'min(568px,calc(100dvh - ' + margin * 2 + 'px))'
    panel.style.borderRadius = (options.radius ?? 18) + 'px'
    log.style.backgroundColor = options.background || '#f3f7f6'
    Object.assign(open.style, {
        height: size + 'px',
        minHeight: size + 'px',
        width: compact ? size + 'px' : 'auto',
        padding: compact ? '0' : '0 18px',
        borderRadius: options.shape === 'square' ? '12px' : '99px',
        maxWidth: 'calc(100vw - ' + margin * 2 + 'px)',
    })
    icon.style.width = icon.style.height = compact ? '26px' : '20px'
    if (options.animation && !matchMedia('(prefers-reduced-motion: reduce)').matches)
        open.animate(
            [
                { transform: 'translateY(12px)', opacity: 0 },
                { transform: 'none', opacity: 1 },
            ],
            { duration: 350 },
        )
    let avatar
    for (const [key, target] of [
        ['logo', el('header')],
        ['avatar', log],
    ]) {
        if (!/^https:\/\//.test(options[key] || '')) continue
        const image = document.createElement('img')
        image.src = options[key]
        image.alt = ''
        image.referrerPolicy = 'no-referrer'
        image.style.cssText =
            'width:38px;height:38px;object-fit:contain;border-radius:50%;margin:0 6px 0 0;background:white'
        image.onerror = () => image.remove()
        if (key === 'logo') target.prepend(image)
        else avatar = image
    }
    const fields = document.createElement('div')
    fields.style.cssText = 'padding:8px 14px;max-height:min(210px,32dvh);overflow:auto;display:grid;gap:6px'
    form.prepend(fields)
    if (options.fields) name.hidden = true
    for (const field of options.fields || []) {
        const input = document.createElement('input')
        input.dataset.key = field.key
        input.placeholder = field.label + (field.required ? ' *' : '')
        input.setAttribute('aria-label', field.label)
        input.type = field.key === 'email' ? 'email' : field.key === 'phone' ? 'tel' : 'text'
        if (field.key === 'phone') input.pattern = '[+]?[0-9 \\(\\)\\-]{8,24}'
        input.required = field.required
        input.maxLength = field.key === 'name' ? 80 : 120
        if (field.key === 'project') input.value = project
        fields.append(input)
    }
    if (options.privacy) {
        const notice = document.createElement('small')
        notice.textContent = options.privacy
        fields.append(notice)
    }
    fields.hidden = !fields.childElementCount
    form.style.maxHeight = '60%'
    form.style.overflow = 'auto'
    if (options.attachments === false) el('#attach').hidden = true
    const sample = []
    const notify = () => {
        if (!options.notify || (document.hidden === false && document.hasFocus())) return
        try {
            const audio = new AudioContext()
            const osc = audio.createOscillator(),
                gain = audio.createGain()
            gain.gain.value = 0.04
            osc.connect(gain).connect(audio.destination)
            osc.onended = () => audio.close()
            osc.start()
            osc.stop(audio.currentTime + 0.16)
        } catch {}
    }
    let store,
        session,
        expiry = 0
    try {
        store = mode === 'local' ? localStorage : sessionStorage
    } catch {}
    function loadSession() {
        let value
        try {
            value = JSON.parse(store?.getItem(key))
        } catch {}
        if (typeof value === 'string') value = null
        if (!value?.id || !/^[a-f0-9]{64}$/.test(value.id) || !(value.until > Date.now())) {
            let old
            try {
                old = store?.getItem(key)
            } catch {}
            const id = /^[a-f0-9]{64}$/.test(old || '')
                ? old
                : Array.from(crypto.getRandomValues(new Uint8Array(32)), (n) =>
                      n.toString(16).padStart(2, '0'),
                  ).join('')
            value = { id, until: Date.now() + 86400000 }
            try {
                store?.setItem(key, JSON.stringify(value))
            } catch {}
        }
        session = value.id
        expiry = value.until
    }
    let cursor = 0,
        anchor = null,
        last = null,
        pending = false,
        dirty = false,
        socket,
        live = false,
        nextRetry = 0,
        delay = 1000,
        timer,
        heartbeat,
        deadline,
        failures = 0,
        epoch = 0
    const seen = new Set()
    const encode = (f) =>
        new Promise((resolve, reject) => {
            const reader = new FileReader()
            reader.onload = () => resolve(reader.result)
            reader.onerror = reject
            reader.readAsDataURL(f)
        })
    function resetHistory() {
        log.replaceChildren()
        seen.clear()
        cursor = 0
        anchor = null
        name.hidden = !!options.fields
        fields.hidden = !fields.childElementCount
        for (const field of fields.querySelectorAll('input')) field.disabled = false
        if (options.banner) {
            const heading = document.createElement('strong')
            heading.textContent = format(options.banner)
            heading.style.cssText = 'display:block;margin-bottom:12px;font-size:18px'
            log.append(heading)
        }
        if (avatar) log.append(avatar)
        if (welcome) {
            const intro = document.createElement('article')
            intro.textContent = welcome.slice(0, 320)
            log.append(intro)
        }
        for (const label of options.shortcuts || []) {
            const button = document.createElement('button')
            button.dataset.shortcut = 'true'
            button.type = 'button'
            button.textContent = format(label)
            button.style.cssText =
                'display:block;margin:6px 0;background:white;border:1px solid #bedad1;padding:6px 12px;text-align:left'
            button.onclick = () => {
                text.value = button.textContent
                form.requestSubmit()
            }
            log.append(button)
        }
    }
    function selected() {
        el('#selected').hidden = !file.files.length
        el('#selected span').textContent = file.files[0]?.name || ''
    }
    el('#attach').onclick = () => file.click()
    el('#selected button').onclick = () => {
        file.value = ''
        selected()
    }
    file.onchange = selected
    function stop() {
        clearTimeout(timer)
        clearInterval(heartbeat)
        clearTimeout(deadline)
        const ws = socket
        socket = undefined
        live = false
        ws?.close()
    }
    function forget() {
        epoch++
        stop()
        session = null
        last = null
        name.value = ''
        for (const input of fields.querySelectorAll('input')) input.value = ''
        file.value = ''
        text.value = ''
        status.textContent = ''
        selected()
        resetHistory()
        panel.hidden = true
        open.hidden = false
        open.setAttribute('aria-expanded', 'false')
        open.focus()
    }
    el('#forget').onclick = () => {
        if (
            confirm('Esquecer esta conversa no navegador? O atendimento continua registrado com a empresa.')
        ) {
            try {
                store?.removeItem(key)
            } catch {}
            forget()
        }
    }
    if (mode === 'local')
        window.addEventListener('storage', (e) => {
            if (e.key === key || e.key === null) forget()
        })
    function toggle() {
        panel.hidden = !panel.hidden
        open.hidden = !panel.hidden
        open.setAttribute('aria-expanded', String(!panel.hidden))
        if (panel.hidden) {
            stop()
            open.focus()
            return
        }
        if (!session || Date.now() >= expiry) {
            loadSession()
            resetHistory()
        }
        connection.textContent = 'Conectando'
        sync()
        if (!preview) (fields.querySelector('input:enabled') || text).focus()
    }
    open.onclick = el('#close').onclick = toggle
    if (preview && options.previewOpen) queueMicrotask(toggle)
    if (!preview && options.delay != null) {
        const timeout = setTimeout(() => {
            if (panel.hidden && !document.hidden) toggle()
        }, options.delay * 1000)
        open.addEventListener('click', () => clearTimeout(timeout), { once: true })
    }
    panel.onkeydown = (e) => {
        if (e.key === 'Escape') toggle()
    }
    const post = async (payload) => {
        if (preview) {
            if (payload.text || payload.file)
                for (const [sender, body] of [
                    ['client', payload.text || 'Anexo'],
                    ['human', 'Mensagem de demonstração. Nenhum envio real.'],
                ]) {
                    sample.push({
                        sender,
                        body,
                        id: String(sample.length + 1),
                        seq: sample.length + 1,
                        at: new Date().toISOString(),
                    })
                }
            return { messages: sample.slice(payload.cursor || 0) }
        }
        const response = await fetch(endpoint, {
            method: 'POST',
            credentials: 'omit',
            cache: 'no-store',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ session, ...payload }),
            signal: AbortSignal.timeout(20000),
        })
        if (!response.ok) throw Object.assign(Error(), { status: response.status })
        return response.json()
    }
    function schedule(ms) {
        clearTimeout(timer)
        if (!panel.hidden && !document.hidden) timer = setTimeout(() => sync(), ms)
    }
    function offline() {
        stop()
        nextRetry = Date.now() + delay
        delay = Math.min(delay * 2, 30000)
        connection.textContent = preview ? 'Prévia · sem envio' : 'Atualização periódica'
        schedule(1500)
    }
    function connect(info) {
        if (!info?.enabled) {
            stop()
            connection.textContent = preview ? 'Prévia · sem envio' : 'Atualização periódica'
            return
        }
        if (socket || Date.now() < nextRetry || panel.hidden || document.hidden) return
        try {
            const url = new URL('/app/' + encodeURIComponent(info.key), info.url)
            if (url.protocol !== 'wss:' && !(url.protocol === 'ws:' && location.protocol === 'http:'))
                throw Error()
            url.search = 'protocol=7&client=nexo&version=1.0'
            const ws = (socket = new WebSocket(url))
            deadline = setTimeout(() => ws.close(), 9000)
            ws.onclose = () => {
                if (socket === ws) offline()
            }
            ws.onmessage = async (event) => {
                if (socket !== ws) return
                try {
                    const msg = JSON.parse(event.data)
                    if (msg.event === 'pusher:connection_established') {
                        const { socket_id } = JSON.parse(msg.data)
                        const { auth } = await post({ socket_id })
                        if (!auth || ws !== socket) throw Error()
                        ws.send(
                            JSON.stringify({
                                event: 'pusher:subscribe',
                                data: { auth, channel: info.channel },
                            }),
                        )
                    } else if (msg.event === 'pusher:ping')
                        ws.send(JSON.stringify({ event: 'pusher:pong', data: {} }))
                    else if (msg.event === 'pusher:error') ws.close()
                    else if (msg.event === 'pusher:pong') clearTimeout(deadline)
                    else if (
                        msg.channel === info.channel &&
                        msg.event === 'pusher_internal:subscription_succeeded'
                    ) {
                        clearTimeout(deadline)
                        live = true
                        delay = 1000
                        connection.textContent = 'Tempo real'
                        heartbeat = setInterval(() => {
                            if (ws.readyState === 1) {
                                ws.send(JSON.stringify({ event: 'pusher:ping', data: {} }))
                                deadline = setTimeout(() => ws.close(), 10000)
                            }
                        }, 25000)
                        sync()
                    } else if (live && msg.channel === info.channel && msg.event === 'refresh') sync()
                } catch {
                    ws.close()
                }
            }
        } catch {
            offline()
        }
    }
    function mediaUrl(m) {
        // A relative URL belongs to the NEXO host, even on a third-party site.
        if (m.file?.startsWith('/api/media/')) return origin + m.file
        if (/^data:image\/(png|jpeg|webp);base64,/.test(m.image || '')) return m.image
        return ''
    }
    function attachmentFor(m, url) {
        const tag = { audio: 'audio', video: 'video', document: 'a' }[m.kind] || 'img'
        const attachment = document.createElement(tag)
        attachment.referrerPolicy = 'no-referrer'
        if (tag === 'a') {
            attachment.textContent = 'Baixar documento'
            attachment.href = url
        } else {
            attachment.controls = true
            attachment.preload = 'metadata'
            attachment.alt = 'Imagem anexada'
            attachment.src = url
        }
        let expires = Date.now() + 12 * 60000
        const refresh = async (event) => {
            if (Date.now() < expires || !m.file) return
            if (!session || Date.now() >= expiry) {
                forget()
                return
            }
            event.preventDefault()
            const current = epoch
            try {
                const data = await post({ cursor: m.seq - 1 })
                if (current !== epoch || panel.hidden) return
                const next = data.messages.find((x) => x.id === m.id)
                const renewed = next && mediaUrl(next)
                if (!renewed) throw Error()
                expires = Date.now() + 12 * 60000
                if (tag === 'a') {
                    attachment.href = renewed
                    attachment.click()
                } else attachment.src = renewed
            } catch {
                if (current === epoch)
                    status.textContent = 'Não foi possível atualizar o anexo. Reabra a conversa.'
            }
        }
        attachment.addEventListener(tag === 'a' ? 'click' : 'error', refresh)
        return attachment
    }
    function append(m) {
        cursor = m.seq
        anchor = m.id
        if (seen.has(m.id)) return
        seen.add(m.id)
        const bubble = document.createElement('article')
        if (m.sender === 'client') bubble.className = 'mine'
        const url = mediaUrl(m)
        bubble.textContent = m.body === '[Anexo]' && url ? '' : m.body
        if (!url && m.mediaStatus)
            bubble.textContent +=
                ' · ' + (m.mediaStatus === 'blocked' ? 'Anexo bloqueado' : 'Anexo indisponível')
        if (url) bubble.append(attachmentFor(m, url))
        const time = document.createElement('small')
        time.textContent = new Date(m.at).toLocaleString('pt-BR', {
            day: '2-digit',
            month: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
        })
        bubble.append(time)
        log.append(bubble)
    }
    async function sync(send = false) {
        if (panel.hidden || (!send && document.hidden)) return
        if (Date.now() >= expiry) {
            forget()
            return
        }
        if (pending) {
            dirty = true
            return
        }
        pending = true
        dirty = false
        const current = epoch
        const button = el('button[type=submit]')
        try {
            const payload = { cursor, anchor }
            if (send) {
                if (!text.value.trim() && !file.files.length) return
                if (file.files[0]?.size > 3145728) {
                    status.textContent = 'O arquivo deve ter até 3 MB.'
                    return
                }
                button.disabled = true
                text.readOnly = true
                el('#attach').disabled = true
                const body = {
                    text: text.value.trim(),
                    name: name.value,
                    profile: !cursor
                        ? Object.fromEntries(
                              [...fields.querySelectorAll('input')].map((i) => [
                                  i.dataset.key,
                                  i.value.trim(),
                              ]),
                          )
                        : undefined,
                    page:
                        !cursor && (options.track || options.pages?.length) ? path?.slice(0, 250) : undefined,
                    utm:
                        !cursor && options.track
                            ? Object.fromEntries(
                                  ['utm_campaign', 'utm_medium', 'utm_source', 'utm_content', 'utm_term'].map(
                                      (k) => [k, new URLSearchParams(location.search).get(k)?.slice(0, 100)],
                                  ),
                              )
                            : undefined,
                    filename: file.files[0]?.name,
                    file: file.files[0] ? await encode(file.files[0]) : undefined,
                }
                if (current !== epoch) return
                const signature = JSON.stringify(body)
                if (last?.signature !== signature) last = { event: crypto.randomUUID(), signature }
                Object.assign(payload, body, { event: last.event })
            }
            const result = await post(payload)
            if (current !== epoch) return
            failures = 0
            const bottom = send || !cursor || log.scrollHeight - log.scrollTop - log.clientHeight < 75
            if (result.reset) resetHistory()
            if (cursor && result.messages.some((m) => m.sender !== 'client' && !seen.has(m.id))) notify()
            for (const m of result.messages) append(m)
            if (cursor) {
                fields.hidden = true
                for (const field of fields.querySelectorAll('input')) field.disabled = true
                log.querySelectorAll('[data-shortcut]').forEach((b) => b.remove())
            }
            if (cursor) name.hidden = true
            if (bottom) log.scrollTop = log.scrollHeight
            if (send) {
                last = null
                text.value = ''
                file.value = ''
                selected()
                status.textContent = ''
            }
            if (!panel.hidden) {
                connection.textContent = live ? 'Tempo real' : 'Atualização periódica'
                connect(result.realtime)
            }
            if (result.more) dirty = true
        } catch (err) {
            if (current !== epoch) return
            failures++
            connection.textContent = 'Reconectando'
            if (send)
                status.textContent =
                    err.status === 422
                        ? 'Confira os dados do formulário, o arquivo e a mensagem.'
                        : 'Envio não confirmado. Tente novamente.'
        } finally {
            pending = false
            button.disabled = false
            text.readOnly = false
            el('#attach').disabled = false
            if (queuedSend) {
                queuedSend = false
                if (current === epoch && !panel.hidden) sync(true)
                else schedule(0)
            } else
                schedule(
                    dirty
                        ? 0
                        : failures
                          ? Math.min(30000, 1500 * 2 ** Math.min(failures, 5))
                          : live
                            ? 45000
                            : 5000,
                )
        }
    }
    let queuedSend = false
    form.onsubmit = (e) => {
        e.preventDefault()
        if (pending) queuedSend = true
        else sync(true)
    }
    text.onkeydown = (e) => {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
            e.preventDefault()
            form.requestSubmit()
        }
    }
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) stop()
        else sync()
    })
    window.addEventListener('online', () => {
        nextRetry = 0
        sync()
    })
    window.addEventListener('pagehide', stop)
    window.addEventListener('pageshow', () => sync())
})()
