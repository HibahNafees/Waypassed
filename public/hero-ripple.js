// Full-screen hero video that ripples under the cursor (T-219).
// The <video> plays hidden; WebGL draws its frames to a canvas, bending them with
// expanding ripples dropped where the pointer moves, plus a slight drift toward the
// cursor. No WebGL, or reduced motion: the plain <video> stays visible instead.
(() => {
  const hero = document.querySelector('[data-ripple]');
  if (!hero) return;
  const video = hero.querySelector('video');
  const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (still) { video.removeAttribute('autoplay'); video.pause(); return; }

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
    uniform sampler2D tex; uniform vec2 res; uniform vec2 media; uniform float time; uniform vec2 mouse; uniform float hover;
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
      // object-fit: cover
      float r = (res.x / res.y) / (media.x / media.y);
      vec2 s = r > 1. ? vec2(1., 1. / r) : vec2(r, 1.);
      vec2 t = (c - .5) * s + .5;
      vec3 col = texture2D(tex, t).rgb;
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
  const uRes = U('res'), uMedia = U('media'), uTime = U('time'), uMouse = U('mouse'), uDrops = U('drops'), uHover = U('hover');

  const tex = gl.createTexture(); gl.bindTexture(gl.TEXTURE_2D, tex);
  gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE); gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
  gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR); gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);

  // Until the video has frames (slow network, or no H.264 support), draw its poster image.
  let poster = null;
  const loadPoster = () => { const img = new Image(); img.onload = () => { poster = img; }; img.src = video.poster; };
  loadPoster();
  video.addEventListener('emptied', () => { poster = null; loadPoster(); });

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
    const src = video.readyState >= 2 ? video : poster;
    if (src) {
      try {
        gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGB, gl.RGB, gl.UNSIGNED_BYTE, src);
      } catch { return fallback(); }
      if (!started) { started = true; resize(); hero.classList.add('rippling'); }
      // Ease toward the cursor by elapsed time, not per frame, so it settles in about a second at any frame rate
      // and then stops completely: nothing moves while the cursor is still (T-221).
      const t = now(), dt = Math.min(t - lastT, .1); lastT = t;
      const k = 1 - Math.exp(-dt * 6);
      mouse[0] += (target[0] - mouse[0]) * k; mouse[1] += (target[1] - mouse[1]) * k;
      if (Math.abs(target[0] - mouse[0]) < 1e-4 && Math.abs(target[1] - mouse[1]) < 1e-4) mouse = target.slice();
      gl.uniform2f(uRes, canvas.width, canvas.height);
      gl.uniform2f(uMedia, src.videoWidth || src.naturalWidth || 16, src.videoHeight || src.naturalHeight || 9);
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

  video.insertAdjacentElement('afterend', canvas);
  resize();
  requestAnimationFrame(frame);
})();
