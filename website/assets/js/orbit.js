// A small perspective scene drawn in logical units. No WebGL, tracking or remote assets.
(() => {
  const scene = document.querySelector("[data-orbit]");
  const canvas = scene?.querySelector("canvas");
  const ctx = canvas?.getContext("2d");
  if (!ctx) return;

  const toggle = scene.querySelector("[data-motion]");
  const isLord = scene.dataset.orbit === "lord";
  const [play, pause] = document.documentElement.lang === "ar"
    ? ["تشغيل الحركة", "إيقاف الحركة"]
    : ["Play animation", "Pause animation"];
  const motion = matchMedia("(prefers-reduced-motion: reduce)");
  const { sin, cos, PI } = Math;
  const tau = 2 * PI;

  function project(x, y, z) {
    const scale = 1080 / (1080 - z);
    return [x * scale, y * scale, scale];
  }

  // The same orthonormal axes orient each orbit, its engraved markings and the moving bead.
  function orbitPoint(angle, radius, tilt, roll) {
    const x = radius * cos(angle);
    const y = radius * sin(angle) * cos(tilt);
    return project(x * cos(roll) - y * sin(roll), x * sin(roll) + y * cos(roll), radius * sin(angle) * sin(tilt));
  }

  function line(color, width = 1) {
    ctx.strokeStyle = color;
    ctx.lineWidth = width;
    ctx.stroke();
  }

  function light(x, y, radius, color) {
    const gradient = ctx.createRadialGradient(x, y, 0, x, y, radius);
    gradient.addColorStop(0, color);
    gradient.addColorStop(1, color.slice(0, 7) + "00");
    ctx.fillStyle = gradient;
    ctx.fillRect(x - radius, y - radius, radius * 2, radius * 2);
  }

  function bead([x, y, scale], gold) {
    const radius = (gold ? 5.5 : 3.5) * scale;
    light(x, y, 30 * scale, gold ? "#ffad2fb0" : "#50bdffd9");
    const gradient = ctx.createRadialGradient(x - radius * .36, y - radius * .46, 0, x, y, radius);
    gradient.addColorStop(0, "#fff");
    gradient.addColorStop(.45, gold ? "#ffe5a0" : "#a5edff");
    gradient.addColorStop(1, gold ? "#c97c09" : "#1c63cf");
    ctx.beginPath();
    ctx.arc(x, y, radius, 0, tau);
    ctx.fillStyle = gradient;
    ctx.fill();
  }

  function ring(radius, tilt, roll, angle, gold) {
    const point = (a, r = radius) => orbitPoint(a, r, tilt, roll);
    const gradient = ctx.createLinearGradient(-radius, 0, radius, 0);
    const stops = gold ? ["#fdac3299", "#ffd66b40", "#fff4c2", "#fdac3255", "#ffe7a9cc"]
                       : ["#397aff99", "#aacdffc0", "#597cff22", "#7bcfffce", "#1c63cfbb"];
    stops.forEach((value, i) => gradient.addColorStop(i / 4, value));

    for (const offset of [0, 4]) {
      ctx.beginPath();
      for (let i = 0; i <= 150; i++) {
        const [x, y] = point(tau * i / 150, radius + offset);
        ctx.lineTo(x, y);
      }
      ctx.closePath();
      line(gradient, offset ? .32 : 1.12);
    }
    if (gold) {
      ctx.beginPath();
      for (let i = 0; i < 180; i++) {
        const tick = angle * .16 + tau * i / 180;
        const [x1, y1] = point(tick, radius + 8);
        const [x2, y2] = point(tick, radius + (i % 5 ? 11 : 17));
        ctx.moveTo(x1, y1);
        ctx.lineTo(x2, y2);
      }
      line(gradient, .75);
    }

    // A graduated tail provides a sense of direction without flashes.
    for (let i = 0; i < 16; i++) {
      const [x, y] = point(angle - i * .034);
      const [endX, endY] = point(angle - (i + 1) * .034);
      ctx.beginPath();
      ctx.moveTo(x, y);
      ctx.lineTo(endX, endY);
      ctx.globalAlpha = 1 - i / 16;
      line(gold ? "#ffe7a9" : "#99dfff", 1.7);
    }
    ctx.globalAlpha = 1;
    bead(point(angle), gold);
  }

  // A rotating shell of latitude lines. Lord AI uses their radially displaced surface.
  function surface(t) {
    const tilt = -.4 + .2 * sin(t * .21);
    const roll = -.52 + .18 * sin(t * .14);
    const rows = isLord ? 72 : 34;
    const samples = isLord ? 100 : 64;
    const c = cos(tilt), s = sin(tilt);
    ctx.save();
    ctx.rotate(roll);
    const stroke = ctx.createLinearGradient(-105, -156, 121, 125);
    stroke.addColorStop(0, "#c6eaff");
    stroke.addColorStop(.47, "#3481ff");
    stroke.addColorStop(.84, "#7ceaff");
    stroke.addColorStop(1, "#ffe7a9");
    const phase = t * .35;

    for (let j = 1; j < rows; j++) {
      const lat = PI * (j / rows - .5);
      const cosLat = cos(lat), sinLat = sin(lat);
      ctx.beginPath();
      for (let i = 0; i <= samples; i++) {
        const lon = tau * i / samples + phase * .36;
        const radius = isLord
          ? 148 + cosLat * (26 * sin(3 * lon + 5 * lat + phase) + 17 * cos(5 * lon - 2 * lat - phase))
          : 177;
        const x = radius * cosLat * cos(lon);
        const y = radius * sinLat;
        const z = radius * cosLat * sin(lon);
        const [u, v, scale] = project(x, y * c - z * s, z * c + y * s);
        ctx.lineTo(u, v);
        if (i % 2 === 0 && scale > 1) {
          ctx.fillStyle = "#bee6ff94";
          ctx.fillRect(u - .7, v - .7, 1.4, 1.4);
        }
      }
      ctx.closePath();
      ctx.globalAlpha = isLord ? .68 : .25;
      line(stroke, isLord ? .95 : .6);
      ctx.globalAlpha = 1;
    }
    ctx.restore();
  }

  function draw(t) {
    ctx.clearRect(-320, -270, 640, 540);
    ctx.fillStyle = "#9ac8ff";
    for (let i = 1; i <= 215; i++) {
      const angle = i * 2.39996 + t * .009;
      const r = Math.sqrt(i / 215);
      ctx.globalAlpha = .68 * sin(i * 4.3) ** 2 * (1 - r ** 5);
      ctx.fillRect(cos(angle) * r * 319, sin(angle) * r * 269, 1.7, 1.7);
    }
    ctx.globalAlpha = 1;
    light(-10, -28, 245, "#164ca979");
    light(-92, -137, 96, "#3a80ff4a");
    light(110, 101, 120, "#0c76ff48");
    if (isLord) light(26, 8, 140, "#007dff90");
    surface(t);
    ring(219, .61, 1.9 + .1 * sin(t * .18), .26 + t * .16, false);
    ring(249, .89, .62 + .08 * sin(t * .22), 3.54 + t * .31, false);
    ring(260, .84, -.49 + .07 * sin(t * .23), .56 + t * .24, true);
  }

  let elapsed = 0;
  let paused = motion.matches;
  let visible = true;
  let last = 0;
  let frame;

  function animate(now) {
    if (now - last >= 1000 / 30) {
      elapsed += Math.min(100, now - last) / 1000;
      draw(elapsed);
      last = now;
    }
    frame = requestAnimationFrame(animate);
  }

  function update() {
    cancelAnimationFrame(frame);
    toggle.classList.toggle("paused", paused);
    toggle.setAttribute("aria-label", paused ? play : pause);
    if (!paused && visible && !document.hidden) {
      last = performance.now();
      frame = requestAnimationFrame(animate);
    }
  }

  function resize() {
    const width = scene.getBoundingClientRect().width;
    if (!width) return;
    canvas.width = Math.round(width * Math.min(devicePixelRatio, 2));
    canvas.height = Math.round(canvas.width * 540 / 640);
    ctx.setTransform(canvas.width / 640, 0, 0, canvas.height / 540, canvas.width / 2, canvas.height / 2);
    draw(elapsed);
  }

  resize();
  scene.querySelector(".orbit-fallback").hidden = true;
  toggle.hidden = false;
  toggle.addEventListener("click", () => {
    paused = !paused;
    update();
  });
  motion.addEventListener("change", () => {
    paused = motion.matches;
    update();
  });
  document.addEventListener("visibilitychange", update);
  window.addEventListener("resize", resize);
  if ("IntersectionObserver" in window) {
    const observer = new IntersectionObserver(([entry]) => {
      visible = entry.isIntersecting;
      update();
    });
    observer.observe(scene);
  }
  update();
})();
