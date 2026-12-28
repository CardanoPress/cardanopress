const E = (r) => {
  const c = r.closest("ul > li"), o = r.closest('[style*="padding-top"]');
  if (!c || !o || !c.contains(o) || o.style.paddingTop !== "100%") return null;
  const l = Array.from(o.children).find((n) => n.contains(r));
  return l && getComputedStyle(l).position === "absolute" ? o : null;
}, y = (r) => {
  const { top: c, bottom: o } = r.getBoundingClientRect();
  return Math.max(0, -o, c - window.innerHeight);
}, M = (r) => {
  const c = /* @__PURE__ */ new Map(), o = /* @__PURE__ */ new Map(), l = /* @__PURE__ */ new Set();
  let n = 30, a = performance.now(), d = 0;
  const u = () => {
    const e = performance.now();
    n = Math.min(30, n + (e - a) / 1500), a = e, clearTimeout(d);
    for (const t of l) {
      if (n < 1) {
        d = window.setTimeout(u, (1 - n) * 1500);
        return;
      }
      n--, w.unobserve(t), l.delete(t), c.get(t)?.(), c.delete(t);
    }
  }, w = new IntersectionObserver((e) => {
    e.forEach(({ isIntersecting: t, target: s }) => {
      clearTimeout(o.get(s)), l.delete(s), !(!t || !c.has(s)) && o.set(s, window.setTimeout(() => {
        l.add(s), u();
      }, 250));
    });
  }, { rootMargin: "200px" }), h = (e, t) => {
    const s = e.getAttribute("src"), A = e.style.opacity;
    e.style.opacity = "0", e.removeAttribute("src"), c.set(t, () => {
      e.loading = "eager", e.setAttribute("src", s), e.style.opacity = A;
    }), w.observe(t);
  }, p = /* @__PURE__ */ new Set(), i = [];
  document.querySelectorAll("ul > li img").forEach((e) => {
    const t = e.src.startsWith(`${r}/`) ? E(e) : null;
    if (!t) return;
    const s = y(t);
    e.loading === "lazy" && !e.complete && s > 200 && !p.has(t) ? (p.add(t), i.push({ image: e, square: t, distance: s })) : n = Math.max(0, n - 1);
  }), i.sort((e, t) => e.distance - t.distance);
  const L = Math.min(n, i.filter(({ distance: e }) => e <= 3e3).length);
  n -= L, i.slice(L).forEach(({ image: e, square: t }) => h(e, t));
}, f = window.cardanoPress?.pacedGateway;
f && "IntersectionObserver" in window && M(f);
