// Full-screen hero video that ripples under the cursor (T-219).
// The <video> plays hidden; WebGL draws its frames to a canvas, bending them with
// expanding ripples dropped where the pointer moves, plus a slight drift toward the
// cursor. Two clips are blended while the page crossfades from one to the next (T-229).
// No WebGL, or reduced motion: the plain <video> elements stay visible instead.
(() => {
  const hero = document.querySelector('[data-ripple]');
  if (!hero) return;
  const vids = [...hero.querySelectorAll('video')];
  const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (still) { vids.forEach(v => { v.removeAttribute('autoplay'); v.pause(); }); return; }
  const FADE = 1.2; // seconds, matches the page's crossfade

  const canvas = document.createElement('canvas');
  canvas.className = 'ripple-canvas';
  canvas.setAttribute('aria-hidden', 'true');
  const gl = canvas.getContext('webgl', { alpha: false, antialias: false, premultipliedAlpha: false });
  if (!gl) return;

  const MAX = 24; // ripples alive at once
  const vs = `attribute vec2 p; varying vec2 v; void main(){ v = p * .5 + .5; gl_Position = vec4(p, 0., 1.); }`;
  const fs = `#ifdef GL_FRAGMENT_PRECISION_HIGH
    precision highp float;
    #else
    precision mediump float;
    #endif
    varying vec2 v;
    uniform sampler2D tex0; uniform sampler2D tex1; uniform float blend; uniform vec2 res; uniform vec2 media0; uniform vec2 media1; uniform float time; uniform vec2 mouse; uniform float hover;
    uniform vec3 drops[${MAX}];
    void main(){
      vec2 uv = v; uv.y = 1. - uv.y;
      float aspect = res.x / res.y;
      vec2 off = vec2(0.); float shine = 0.;
      for (int i = 0; i < ${MAX}; i++) {
        vec3 d = drops[i];
        float age = time - d.z;
        if (d.z <= 0. || age > 1.8) continue;
        vec2 diff = (uv - d.xy) * vec2(aspect, 1.);
        float dist = length(diff);
        float front = age * .32;                      // ring radius grows over time
        float ring = exp(-pow((dist - front) * 9., 2.));
        float w = sin((dist - front) * 48.) * ring * exp(-age * 2.4) * .026;
        off += normalize(diff + 1e-5) * w / vec2(aspect, 1.);
        shine += w * 9.;
      }
      // Soft lens under the cursor: a still bulge that only moves when the cursor does (T-221).
      vec2 md = (uv - mouse) * vec2(aspect, 1.);
      float lens = smoothstep(.22, 0., length(md)) * hover;
      off -= md / vec2(aspect, 1.) * lens * .12;
      // Drift toward the cursor, inside a slightly zoomed frame so no edges show.
      vec2 drift = (mouse - .5) * .03;
      vec2 c = (uv - .5) / 1.05 + .5 + drift + off;
      // object-fit: cover, per clip
      float r0 = (res.x / res.y) / (media0.x / media0.y), r1 = (res.x / res.y) / (media1.x / media1.y);
      vec2 s0 = r0 > 1. ? vec2(1., 1. / r0) : vec2(r0, 1.), s1 = r1 > 1. ? vec2(1., 1. / r1) : vec2(r1, 1.);
      vec3 col = mix(texture2D(tex0, (c - .5) * s0 + .5).rgb, texture2D(tex1, (c - .5) * s1 + .5).rgb, smoothstep(0., 1., blend));
      col += vec3(.75, .95, 1.) * max(shine, 0.) * .5;   // light catching the wave tops
      gl_FragColor = vec4(col, 1.);
    }`;
  const sh = (type, src) => { const s = gl.createShader(type); gl.shaderSource(s, src); gl.compileShader(s); return gl.getShaderParameter(s, gl.COMPILE_STATUS) ? s : null; };
  const v = sh(gl.VERTEX_SHADER, vs), f = sh(gl.FRAGMENT_SHADER, fs);
  if (!v || !f) return;
  const prog = gl.createProgram(); gl.attachShader(prog, v); gl.attachShader(prog, f); gl.linkProgram(prog);
  if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) return;
  gl.useProgram(prog);

  const buf = gl.createBuffer(); gl.bindBuffer(gl.ARRAY_BUFFER, buf);
  gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 1, -1, -1, 1, 1, 1]), gl.STATIC_DRAW);
  const loc = gl.getAttribLocation(prog, 'p'); gl.enableVertexAttribArray(loc); gl.vertexAttribPointer(loc, 2, gl.FLOAT, false, 0, 0);
  const U = n => gl.getUniformLocation(prog, n);
  const uRes = U('res'), uMedia = [U('media0'), U('media1')], uBlend = U('blend'), uTime = U('time'), uMouse = U('mouse'), uDrops = U('drops'), uHover = U('hover');

  const texs = [0, 1].map(i => {
    const t = gl.createTexture(); gl.activeTexture(gl.TEXTURE0 + i); gl.bindTexture(gl.TEXTURE_2D, t);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE); gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR); gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
    gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGB, 1, 1, 0, gl.RGB, gl.UNSIGNED_BYTE, new Uint8Array([0, 0, 0]));
    gl.uniform1i(U('tex' + i), i);
    return t;
  });

  // Until a clip has frames (slow network, or no H.264 support), draw its poster image.
  const posters = {};
  const posterOf = v => {
    const url = v.poster; if (!url) return null;
    if (!posters[url]) { const img = new Image(); posters[url] = img; img.src = url; }
    return posters[url].complete && posters[url].naturalWidth ? posters[url] : null;
  };
  const media = [[16, 9], [16, 9]], has = [false, false];
  const upload = i => {
    const v = vids[i]; if (!v) return false;
    const src = v.readyState >= 2 ? v : posterOf(v);
    if (!src) return false;
    gl.activeTexture(gl.TEXTURE0 + i);
    gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGB, gl.RGB, gl.UNSIGNED_BYTE, src);
    has[i] = true;
    media[i] = [src.videoWidth || src.naturalWidth || 16, src.videoHeight || src.naturalHeight || 9];
    return true;
  };
  let blend = vids[1] && vids[1].classList.contains('on') ? 1 : 0;

  const drops = new Float32Array(MAX * 3); let next = 0;
  const t0 = performance.now(); const now = () => (performance.now() - t0) / 1000;
  const drop = (x, y) => { drops.set([x, y, now()], next * 3); next = (next + 1) % MAX; };
  let mouse = [.5, .5], target = [.5, .5], last = 0, lastXY = [0, 0], hover = 0, hoverTarget = 0;
  const rel = e => { const r = hero.getBoundingClientRect(); return [(e.clientX - r.left) / r.width, (e.clientY - r.top) / r.height]; };
  hero.addEventListener('pointermove', e => {
    const p = rel(e); target = p; hoverTarget = 1;
    const moved = Math.hypot(p[0] - lastXY[0], p[1] - lastXY[1]);
    if (performance.now() - last > 60 && moved > .01) { drop(p[0], p[1]); last = performance.now(); lastXY = p; }
  });
  hero.addEventListener('pointerdown', e => { const p = rel(e); drop(p[0], p[1]); });
  hero.addEventListener('pointerleave', () => { target = [.5, .5]; hoverTarget = 0; });

  const resize = () => {
    const dpr = Math.min(window.devicePixelRatio || 1, 1.5);
    canvas.width = Math.round(hero.clientWidth * dpr); canvas.height = Math.round(hero.clientHeight * dpr);
    gl.viewport(0, 0, canvas.width, canvas.height);
  };
  window.addEventListener('resize', resize);

  let visible = true;
  new IntersectionObserver(([e]) => { visible = e.isIntersecting; if (visible) requestAnimationFrame(frame); }).observe(hero);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) requestAnimationFrame(frame); });

  let started = false, lastT = 0;
  function frame() {
    if (!visible || document.hidden) return;
    // Which clip is showing: the page marks it with .on. Ease blend toward it over FADE seconds.
    const t = now(), raw = t - lastT, dt = Math.min(raw, .1); lastT = t;
    const goal = vids[1] && vids[1].classList.contains('on') ? 1 : 0;
    const step = Math.min(raw, .25) / FADE; // its own cap, so slow devices still finish the fade on time
    blend += Math.sign(goal - blend) * Math.min(Math.abs(goal - blend), step);
    // Only feed the GPU the clips that are visible: one normally, both during a crossfade.
    let ok;
    try {
      const need0 = blend < 1, need1 = blend > 0;
      // A clip with no fresh frame keeps its last one, so the picture never freezes waiting on it.
      const a = need0 ? upload(0) || has[0] : true, b = need1 ? upload(1) || has[1] : true;
      ok = (a && b) || (has[0] || has[1]);
    } catch { return fallback(); }
    if (ok) {
      if (!started) { started = true; resize(); hero.classList.add('rippling'); }
      // Ease toward the cursor by elapsed time, not per frame, so it settles in about a second at any frame rate
      // and then stops completely: nothing moves while the cursor is still (T-221).
      const k = 1 - Math.exp(-dt * 6);
      mouse[0] += (target[0] - mouse[0]) * k; mouse[1] += (target[1] - mouse[1]) * k;
      if (Math.abs(target[0] - mouse[0]) < 1e-4 && Math.abs(target[1] - mouse[1]) < 1e-4) mouse = target.slice();
      gl.uniform2f(uRes, canvas.width, canvas.height);
      gl.uniform2f(uMedia[0], media[0][0], media[0][1]); gl.uniform2f(uMedia[1], media[1][0], media[1][1]);
      gl.uniform1f(uBlend, blend);
      gl.uniform1f(uTime, now());
      hover += (hoverTarget - hover) * k; if (Math.abs(hoverTarget - hover) < 1e-3) hover = hoverTarget;
      gl.uniform2f(uMouse, mouse[0], mouse[1]);
      gl.uniform1f(uHover, hover);
      gl.uniform3fv(uDrops, drops);
      gl.drawArrays(gl.TRIANGLE_STRIP, 0, 4);
    }
    requestAnimationFrame(frame);
  }
  function fallback() { hero.classList.remove('rippling'); canvas.remove(); }

  vids[vids.length - 1].insertAdjacentElement('afterend', canvas);
  resize();
  requestAnimationFrame(frame);
})();
