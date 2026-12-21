/**
 * OrtoTraceability ParticleLogo component.
 * Renders the circular dual-track traceability mark from its original SVG Path2D
 * with hurricane vortex dispersion/reformation, hover interaction, prefers-reduced-motion,
 * and automatic tab visibility throttling.
 */
(function () {
  const SYMBOL_PATH =
    'm 63.804687,15.255859 c -6.925812,0.02475 -13.891159,1.52354 -20.408203,4.5625 a 6.75,6.75 0 0 0 -3.263672,8.96875 6.75,6.75 0 0 0 8.970704,3.265625 C 61.6964,26.18055 76.515095,28.237162 87.033203,37.316406 97.551312,46.39565 101.7512,60.756758 97.78125,74.072266 a 6.750675,6.750675 0 0 0 -0.01758,0.05664 C 96.936554,76.994641 96.340533,77.464515 95.492187,77.75 H 87 A 6.75,6.75 0 0 0 80.25,84.5 6.75,6.75 0 0 0 87,91.25 h 9.800781 a 6.750675,6.750675 0 0 0 1.69336,-0.216797 C 104.57053,89.457842 108.95167,84.018596 110.72656,77.888672 116.18564,59.523334 110.3608,39.618676 95.855469,27.097656 86.783286,19.266537 75.347708,15.21461 63.804687,15.255859 Z M83.2 84.5 A3.8 3.8 0 1 0 90.8 84.5 A3.8 3.8 0 1 0 83.2 84.5 Z';

  class ParticleLogo {
    constructor(canvas, options = {}) {
      this.canvas = canvas;
      this.ctx = canvas.getContext('2d');
      if (!this.ctx) {
        throw new Error('Canvas 2D context unavailable');
      }

      this.path = new Path2D(options.path || SYMBOL_PATH);
      this.particles = [];
      this.density = options.density || 2;
      this.dark = Boolean(options.dark);
      this.pointer = { x: -1000, y: -1000, active: false };
      this.motion = window.matchMedia('(prefers-reduced-motion: reduce)');
      this.paused = this.motion.matches;
      this.frame = 0;
      this.last = 0;
      this.vortexStart = null;
      this.vortexIntroScheduled = false;

      this.resizeObserver = new ResizeObserver(() => this.resize());
      this.resizeObserver.observe(canvas);

      this.handlers = {
        move: (e) => {
          const r = canvas.getBoundingClientRect();
          this.pointer.x = e.clientX - r.left;
          this.pointer.y = e.clientY - r.top;
          this.pointer.active = e.pointerType !== 'touch' || e.buttons > 0;
        },
        leave: () => {
          this.pointer.active = false;
        },
        click: () => {
          if (!this.paused) {
            this.triggerVortex();
          }
        },
        visibility: () => {
          if (document.hidden) {
            cancelAnimationFrame(this.frame);
            this.frame = 0;
          } else if (!this.paused) {
            this.start();
          }
        },
      };

      canvas.addEventListener('pointermove', this.handlers.move);
      canvas.addEventListener('pointerdown', this.handlers.move);
      canvas.addEventListener('click', this.handlers.click);
      ['pointerleave', 'pointerup', 'pointercancel'].forEach((ev) =>
        canvas.addEventListener(ev, this.handlers.leave)
      );
      document.addEventListener('visibilitychange', this.handlers.visibility);

      this.motion.addEventListener('change', (e) => {
        if (e.matches) {
          this.setPaused(true);
        }
      });

      this.resize();
      this.start();

      if (!this.paused && options.autoVortex !== false && !this.vortexIntroScheduled) {
        this.vortexIntroScheduled = true;
        setTimeout(() => {
          if (!this.paused && !document.hidden) {
            this.triggerVortex();
          }
        }, 320);
      }
    }

    triggerVortex() {
      this.vortexStart = performance.now();
      const cx = this.w / 2;
      const cy = this.h / 2;
      for (const p of this.particles) {
        const dx = p.x - cx;
        const dy = p.y - cy;
        const dist = Math.hypot(dx, dy) || 1;
        // Impulso inicial radial + leve giro tangencial
        const burst = 2.6 + Math.random() * 2.8;
        p.vx += (dx / dist) * burst - (dy / dist) * 1.4;
        p.vy += (dy / dist) * burst + (dx / dist) * 1.4;
      }
    }

    resize() {
      const rect = this.canvas.getBoundingClientRect();
      this.w = rect.width;
      this.h = rect.height;
      if (!this.w || !this.h) return;

      const dpr = Math.min(window.devicePixelRatio || 1, 2);
      this.canvas.width = Math.round(this.w * dpr);
      this.canvas.height = Math.round(this.h * dpr);
      this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

      this.createPoints();
      if (this.paused) {
        this.setPaused(true);
      } else {
        this.draw();
      }
    }

    createPoints() {
      const m = document.createElement('canvas');
      const size = 440;
      m.width = m.height = size;
      const g = m.getContext('2d', { willReadFrequently: true });

      g.scale(size / 128, size / 128);
      g.fillStyle = '#0f172a';
      g.fill(this.path, 'evenodd');
      g.translate(128, 128);
      g.rotate(Math.PI);
      g.fillStyle = '#0284c7';
      g.fill(this.path, 'evenodd');

      const pixels = g.getImageData(0, 0, size, size).data;
      // 78% do canvas para dar respiro ao giro de furacão sem cortar nas bordas
      const scale = Math.min(this.w * 0.78, this.h * 0.78) / size;
      const ox = (this.w - size * scale) / 2;
      const oy = (this.h - size * scale) / 2;
      const target = [0, 4.6, 3.6, 2.7][this.density] || 3.6;
      const step = Math.max(2.4, target);
      const points = [];

      for (let y = step * 0.5; y < size; y += step) {
        for (let x = step * 0.5; x < size; x += step) {
          const px = Math.round(x + (Math.random() - 0.5) * step * 0.85);
          const py = Math.round(y + (Math.random() - 0.5) * step * 0.85);
          if (px < 0 || px >= size || py < 0 || py >= size) continue;

          const i = (py * size + px) * 4;
          if (pixels[i + 3] < 215) continue;

          const tx = ox + px * scale;
          const ty = oy + py * scale;

          points.push({
            x: tx,
            y: ty,
            tx,
            ty,
            vx: 0,
            vy: 0,
            phase: Math.random() * Math.PI * 2,
            swirlBias: 0.8 + Math.random() * 0.5,
            blue: pixels[i + 2] > 100,
            radius: Math.max(0.9, (0.9 + Math.random() * 0.55) * scale * (step / 3.1)),
            opacity: 0.58 + Math.random() * 0.42,
          });
        }
      }

      this.particles = points;
    }

    draw() {
      this.ctx.clearRect(0, 0, this.w, this.h);
      const g = this.ctx;
      for (const p of this.particles) {
        g.globalAlpha = p.opacity;
        g.fillStyle = p.blue
          ? this.dark ? '#38bdf8' : '#0284c7'
          : this.dark ? '#e6edf7' : '#0f172a';
        g.beginPath();
        g.arc(p.x, p.y, p.radius, 0, Math.PI * 2);
        g.fill();
      }
      g.globalAlpha = 1;
    }

    tick(t) {
      if (this.paused || document.hidden) return;
      const dt = this.last ? Math.min((t - this.last) / 16.6667, 2) : 1;
      this.last = t;

      const cx = this.w / 2;
      const cy = this.h / 2;
      const maxR = Math.min(this.w, this.h) * 0.44;
      const hoverRadius = Math.min(58, this.w * 0.32);

      const elapsed = this.vortexStart !== null ? t - this.vortexStart : null;
      const inDisperse = elapsed !== null && elapsed < 420;
      const inSwirl = elapsed !== null && elapsed >= 420 && elapsed < 1450;

      if (elapsed !== null && elapsed > 2600) {
        this.vortexStart = null;
      }

      for (const p of this.particles) {
        if (inDisperse) {
          // Fase 1: dispersão radial com início de giro
          const dx = p.x - cx;
          const dy = p.y - cy;
          const dist = Math.hypot(dx, dy) || 1;
          const nx = dx / dist;
          const ny = dy / dist;
          const outward = dist < maxR ? 0.34 * p.swirlBias : -0.18;
          p.vx += (nx * outward - ny * 0.42 * p.swirlBias) * dt;
          p.vy += (ny * outward + nx * 0.42 * p.swirlBias) * dt;
          p.vx *= Math.pow(0.92, dt);
          p.vy *= Math.pow(0.92, dt);
        } else if (inSwirl) {
          // Fase 2: vórtice / furacão ao redor do centro
          const dx = p.x - cx;
          const dy = p.y - cy;
          const dist = Math.hypot(dx, dy) || 1;
          const nx = dx / dist;
          const ny = dy / dist;

          const swirlProgress = (elapsed - 420) / 1030;
          const tangentStrength = (1.15 - swirlProgress * 0.35) * p.swirlBias * (1 + (maxR - Math.min(dist, maxR)) / (maxR * 1.4));
          const targetOrbit = maxR * (0.45 + 0.42 * (1 - swirlProgress * 0.45));
          const radialPull = (targetOrbit - dist) * 0.025;

          p.vx += (-ny * tangentStrength + nx * radialPull) * dt;
          p.vy += (nx * tangentStrength + ny * radialPull) * dt;
          p.vx *= Math.pow(0.91, dt);
          p.vy *= Math.pow(0.91, dt);
        } else {
          // Fase 3: recomposição elástica + respiração sutil + reação ao cursor
          const phase = t * 0.0014 + p.phase;
          const x = p.tx + Math.sin(phase) * 1.0;
          const y = p.ty + Math.cos(phase * 0.85) * 1.0;
          const spring = elapsed !== null ? 0.055 : 0.032;

          p.vx += (x - p.x) * spring * dt;
          p.vy += (y - p.y) * spring * dt;

          if (this.pointer.active) {
            const dx = p.x - this.pointer.x;
            const dy = p.y - this.pointer.y;
            const d = Math.hypot(dx, dy);
            if (d < hoverRadius && d > 0.1) {
              const force = Math.pow(1 - d / hoverRadius, 2) * 5.0 * dt;
              p.vx += (dx / d) * force;
              p.vy += (dy / d) * force;
            }
          }

          p.vx *= Math.pow(0.83, dt);
          p.vy *= Math.pow(0.83, dt);
        }

        p.x += p.vx * dt;
        p.y += p.vy * dt;
      }

      this.draw();
      this.frame = requestAnimationFrame((ts) => this.tick(ts));
    }

    start() {
      if (!this.paused && !this.frame) {
        this.last = 0;
        this.frame = requestAnimationFrame((ts) => this.tick(ts));
      }
    }

    setTheme(dark) {
      this.dark = Boolean(dark);
      this.draw();
    }

    setPaused(value) {
      this.paused = value;
      if (value) {
        cancelAnimationFrame(this.frame);
        this.frame = 0;
        this.vortexStart = null;
        for (const p of this.particles) {
          p.x = p.tx;
          p.y = p.ty;
          p.vx = 0;
          p.vy = 0;
        }
        this.draw();
      } else {
        this.start();
      }
    }
  }

  window.initOrtoParticleLogo = function (canvasId, fallbackId, options = {}) {
    const canvas = document.getElementById(canvasId);
    const fallback = fallbackId ? document.getElementById(fallbackId) : null;
    if (!canvas) return null;

    try {
      const instance = new ParticleLogo(canvas, options);
      if (fallback) {
        fallback.style.display = 'none';
      }
      return instance;
    } catch (err) {
      console.warn('ParticleLogo fallback active:', err);
      return null;
    }
  };
})();
