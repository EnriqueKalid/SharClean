/**
 * Dividir un PDF con varios documentos del expediente (asistido).
 *  · Muestra cada página en miniatura; el usuario asigna a qué documento pertenece.
 *  · Si la página trae texto (PDF digital), sugiere el tipo por palabras clave.
 *  · Las páginas con el mismo tipo se unen en un PDF y se suben al expediente (acción doc_upload).
 * Todo ocurre en el navegador con pdf.js y pdf-lib auto-hospedados (assets/vendor/).
 * Configuración: <script type="application/json" id="pdf-dividir-cfg">{empId, csrf, tipos:[{id,nombre,categoria}]}</script>
 */
(function () {
  'use strict';
  const cfgEl = document.getElementById('pdf-dividir-cfg');
  const input = document.getElementById('split-file');
  const box   = document.getElementById('split');
  if (!cfgEl || !input || !box) return;
  const cfg = JSON.parse(cfgEl.textContent);

  const grid    = box.querySelector('.split-grid');
  const resumen = box.querySelector('.split-resumen');
  const estado  = box.querySelector('.split-estado');
  const btnOk   = box.querySelector('.split-guardar');
  const btnNo   = box.querySelector('.split-cancelar');
  const dlg     = document.getElementById('split-zoom');

  let pdfjs = null, pdfDoc = null, bytes = null, nombreArchivo = '';
  const paginas = [];   // {sel, nombre, sugerido}

  /* ── Sugerencias por palabras clave (texto sin acentos, minúsculas) ── */
  const REGLAS = [
    [/constancia de situacion fiscal|cedula de identificacion fiscal|servicio de administracion tributaria/, /fiscal|rfc/],
    [/acta de nacimiento|registro civil/, /acta/],
    [/instituto nacional electoral|credencial para votar/, /\bine\b|identificacion/],
    [/numero de seguridad social|instituto mexicano del seguro social|asignacion.{0,20}nss/, /seguro social|nss|imss/],
    [/clave unica de registro de poblacion/, /curp/],
    [/contrato individual de trabajo|contrato de trabajo/, /contrato/],
    [/antecedentes no penales|no antecedentes penales/, /penales/],
    [/certificado medico|aptitud fisica|apto para/, /medico/],
    [/carta de recomendacion|recomiendo ampliamente/, /recomendacion/],
    [/estado de cuenta|clabe interbancaria|\bclabe\b/, /bancari|clabe/],
    [/comision federal de electricidad|\bcfe\b|telmex|recibo de luz|agua potable|predial|izzi|totalplay|megacable|naturgy|gas natural/, /domicilio/],
    [/certificado de (bachillerato|secundaria|estudios|preparatoria)|secretaria de educacion publica|titulo profesional|cedula profesional/, /estudios/],
    [/solicitud de empleo|curriculum|experiencia laboral/, /solicitud|curriculum|\bcv\b/],
  ];
  const sinAcentos = s => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  function sugerir(texto) {
    const t = sinAcentos(texto);
    if (t.replace(/\s/g, '').length < 20) return null;
    for (const [re, tipoRe] of REGLAS) {
      if (!re.test(t)) continue;
      const tipo = cfg.tipos.find(x => tipoRe.test(sinAcentos(x.nombre)));
      if (tipo) return String(tipo.id);
    }
    return null;
  }

  /* ── Carga perezosa de librerías ── */
  async function cargarLibs() {
    if (!pdfjs) {
      pdfjs = await import('./vendor/pdf.min.js');
      pdfjs.GlobalWorkerOptions.workerSrc = 'assets/vendor/pdf.worker.min.js';
    }
    if (!window.PDFLib) {
      await new Promise((ok, err) => {
        const s = document.createElement('script');
        s.src = 'assets/vendor/pdf-lib.min.js'; s.onload = ok; s.onerror = () => err(new Error('pdf-lib'));
        document.head.appendChild(s);
      });
    }
  }

  function opciones() {
    let html = '<option value="">— Sin asignar (no se guarda) —</option>';
    let cat = null;
    cfg.tipos.forEach(t => {
      if (t.categoria !== cat) { if (cat !== null) html += '</optgroup>'; cat = t.categoria; html += '<optgroup label="' + esc(cat) + '">'; }
      html += '<option value="' + t.id + '">' + esc(t.nombre) + '</option>';
    });
    if (cat !== null) html += '</optgroup>';
    return html + '<option value="extra">Documento adicional…</option>';
  }
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  async function render(pagina, canvas, ancho) {
    const vp0 = pagina.getViewport({ scale: 1 });
    const escala = ancho / vp0.width;
    const vp = pagina.getViewport({ scale: escala * (window.devicePixelRatio || 1) });
    canvas.width = vp.width; canvas.height = vp.height;
    canvas.style.aspectRatio = vp.width + ' / ' + vp.height;
    await pagina.render({ canvasContext: canvas.getContext('2d'), viewport: vp }).promise;
  }

  /* ── Abrir el PDF ── */
  input.addEventListener('change', async () => {
    const f = input.files[0];
    input.value = '';
    if (!f) return;
    box.hidden = false;
    grid.innerHTML = ''; paginas.length = 0; btnOk.disabled = true;
    estado.textContent = 'Abriendo el PDF…';
    box.scrollIntoView({ behavior: 'smooth', block: 'start' });
    try {
      await cargarLibs();
      bytes = new Uint8Array(await f.arrayBuffer());
      nombreArchivo = f.name.replace(/\.pdf$/i, '');
      pdfDoc = await pdfjs.getDocument({ data: bytes.slice(), isEvalSupported: false }).promise;
    } catch (e) {
      estado.textContent = 'No se pudo abrir el archivo. Verifique que sea un PDF sin contraseña.';
      return;
    }
    const total = pdfDoc.numPages;
    if (total > 80) { estado.textContent = 'El PDF tiene ' + total + ' páginas; el máximo es 80. Divídalo en partes.'; return; }
    const ops = opciones();
    let sugeridas = 0;
    for (let i = 1; i <= total; i++) {
      estado.textContent = 'Leyendo página ' + i + ' de ' + total + '…';
      const card = document.createElement('div');
      card.className = 'split-page';
      card.innerHTML =
        '<button type="button" class="split-thumb" aria-label="Ver página ' + i + ' en grande"><canvas></canvas></button>' +
        '<div class="split-meta"><strong>Página ' + i + '</strong><span class="split-sug" hidden>Sugerido</span></div>' +
        '<label class="sr-only" for="sp-' + i + '">Documento de la página ' + i + '</label>' +
        '<select id="sp-' + i + '">' + ops + '</select>' +
        '<label class="sr-only" for="sn-' + i + '">Nombre del documento adicional</label>' +
        '<input type="text" id="sn-' + i + '" maxlength="150" placeholder="Nombre del documento" hidden>';
      grid.appendChild(card);
      const sel = card.querySelector('select'), nom = card.querySelector('input'), badge = card.querySelector('.split-sug');
      const p = { sel, nom, num: i };
      paginas.push(p);
      sel.addEventListener('change', () => {
        badge.hidden = true;
        nom.hidden = sel.value !== 'extra';
        if (sel.value === 'extra' && !nom.value) {
          const prev = paginas[i - 2];
          if (prev && prev.sel.value === 'extra') nom.value = prev.nom.value;   // continúa el anterior
          nom.focus();
        }
        actualizar();
      });
      nom.addEventListener('input', actualizar);
      card.querySelector('.split-thumb').addEventListener('click', () => zoom(i));
      try {
        const pagina = await pdfDoc.getPage(i);
        await render(pagina, card.querySelector('canvas'), 170);
        const tc = await pagina.getTextContent();
        const sug = sugerir(tc.items.map(x => x.str).join(' '));
        if (sug) { sel.value = sug; badge.hidden = false; sugeridas++; }
      } catch (e) { /* página ilegible: queda sin asignar */ }
    }
    estado.textContent = total + ' página(s). ' + (sugeridas
      ? sugeridas + ' con sugerencia automática (revíselas). '
      : 'No se detectó texto para sugerir (documento escaneado): asigne cada página. ')
      + 'Las páginas con el mismo documento se guardan juntas en un solo PDF.';
    actualizar();
  });

  async function zoom(i) {
    if (!dlg || !pdfDoc) return;
    const c = dlg.querySelector('canvas');
    dlg.querySelector('.split-zoom-tit').textContent = 'Página ' + i;
    dlg.showModal();
    await render(await pdfDoc.getPage(i), c, Math.min(820, window.innerWidth - 60));
  }
  if (dlg) dlg.querySelector('.split-zoom-cerrar').addEventListener('click', () => dlg.close());

  /* ── Agrupar páginas por documento ── */
  function grupos() {
    const g = new Map();
    for (const p of paginas) {
      const v = p.sel.value;
      if (!v) continue;
      const nombre = v === 'extra' ? p.nom.value.trim() : '';
      const clave = v === 'extra' ? 'extra:' + nombre.toLowerCase() : v;
      if (!g.has(clave)) g.set(clave, { tipoId: v === 'extra' ? null : v, nombre, paginas: [],
        etiqueta: v === 'extra' ? (nombre || 'Documento adicional sin nombre') : cfg.tipos.find(t => String(t.id) === v).nombre });
      g.get(clave).paginas.push(p.num - 1);
    }
    return [...g.values()];
  }

  function actualizar() {
    const gs = grupos();
    const sinAsignar = paginas.filter(p => !p.sel.value).length;
    const faltaNombre = gs.some(g => g.tipoId === null && !g.nombre);
    resumen.innerHTML = gs.length
      ? 'Se guardarán <strong>' + gs.length + ' documento(s)</strong>: ' + gs.map(g => esc(g.etiqueta) + ' (' + g.paginas.length + ' pág.)').join(', ')
        + (sinAsignar ? '. <span class="split-warn">' + sinAsignar + ' página(s) sin asignar no se guardarán.</span>' : '.')
      : 'Asigne al menos una página a un documento.';
    if (faltaNombre) resumen.innerHTML += ' <span class="split-warn">Escriba el nombre del documento adicional.</span>';
    btnOk.disabled = !gs.length || faltaNombre;
  }

  /* ── Generar cada PDF y subirlo al expediente ── */
  btnOk.addEventListener('click', async () => {
    const gs = grupos();
    if (!gs.length) return;
    btnOk.disabled = true; btnNo.disabled = true;
    let origen;
    try { origen = await PDFLib.PDFDocument.load(bytes, { ignoreEncryption: true }); }
    catch (e) { estado.textContent = 'No se pudo procesar el PDF (¿tiene contraseña?).'; btnNo.disabled = false; return; }
    let ok = 0;
    for (const [n, g] of gs.entries()) {
      estado.textContent = 'Guardando ' + (n + 1) + ' de ' + gs.length + ': ' + g.etiqueta + '…';
      try {
        const nuevo = await PDFLib.PDFDocument.create();
        (await nuevo.copyPages(origen, g.paginas)).forEach(pg => nuevo.addPage(pg));
        const blob = new Blob([await nuevo.save()], { type: 'application/pdf' });
        const fd = new FormData();
        fd.append('csrf_token', cfg.csrf);
        fd.append('action', 'doc_upload');
        fd.append('id', cfg.empId);
        if (g.tipoId) fd.append('tipo_id', g.tipoId); else fd.append('doc_nombre', g.nombre);
        const rango = g.paginas.length === 1 ? 'pág ' + (g.paginas[0] + 1) : 'págs ' + g.paginas.map(x => x + 1).join(',');
        fd.append('documento[]', blob, (g.etiqueta + ' - ' + nombreArchivo + ' (' + rango + ').pdf').replace(/[\\/:*?"<>|]+/g, ' '));
        // redirect: 'manual' → el aviso del servidor queda en sesión y se muestra al final, todos juntos
        const r = await fetch('empleados.php', { method: 'POST', body: fd, credentials: 'same-origin', redirect: 'manual' });
        if (r.type === 'opaqueredirect' || r.ok) ok++;
      } catch (e) { /* se reporta al recargar (flash del servidor) */ }
    }
    estado.textContent = ok + ' de ' + gs.length + ' documento(s) enviados. Actualizando expediente…';
    location.href = 'empleados.php?edit=' + encodeURIComponent(cfg.empId) + '&tab=expediente';
  });

  btnNo.addEventListener('click', () => {
    box.hidden = true; grid.innerHTML = ''; paginas.length = 0; pdfDoc = null; bytes = null;
  });
})();
