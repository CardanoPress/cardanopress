const E = (n) => {
  const r = n.closest("ul > li"), s = n.closest('[style*="padding-top"]');
  if (!r || !s || !r.contains(s) || s.style.paddingTop !== "100%") return null;
  const l = Array.from(s.children).find((o) => o.contains(n));
  return l && getComputedStyle(l).position === "absolute" ? s : null;
}, y = (n) => n.loading === "lazy" && !n.complete && !n.matches("[srcset], picture > img"), M = (n) => {
  const { top: r, bottom: s } = n.getBoundingClientRect();
  return Math.max(0, -s, r - window.innerHeight);
}, b = (n) => {
  const r = /* @__PURE__ */ new Map(), s = /* @__PURE__ */ new Map(), l = /* @__PURE__ */ new Set();
  let o = 30, a = performance.now(), d = 0;
  const u = () => {
    const e = performance.now();
    o = Math.min(30, o + (e - a) / 1500), a = e, clearTimeout(d);
    for (const t of l) {
      if (o < 1) {
        d = window.setTimeout(u, (1 - o) * 1500);
        return;
      }
      o--, w.unobserve(t), l.delete(t), r.get(t)?.(), r.delete(t);
    }
  }, w = new IntersectionObserver((e) => {
    e.forEach(({ isIntersecting: t, target: c }) => {
      clearTimeout(s.get(c)), l.delete(c), !(!t || !r.has(c)) && s.set(c, window.setTimeout(() => {
        l.add(c), u();
      }, 250));
    });
  }, { rootMargin: "200px" }), h = (e, t) => {
    const c = e.getAttribute("src"), A = e.style.opacity;
    e.style.opacity = "0", e.removeAttribute("src"), r.set(t, () => {
      e.loading = "eager", e.setAttribute("src", c), e.style.opacity = A;
    }), w.observe(t);
  }, p = /* @__PURE__ */ new Set(), i = [];
  document.querySelectorAll("ul > li img").forEach((e) => {
    const t = e.src.startsWith(`${n}/`) ? E(e) : null;
    if (!t) return;
    const c = M(t);
    y(e) && c > 200 && !p.has(t) ? (p.add(t), i.push({ image: e, square: t, distance: c })) : o = Math.max(0, o - 1);
  }), i.sort((e, t) => e.distance - t.distance);
  const L = Math.min(o, i.filter(({ distance: e }) => e <= 3e3).length);
  o -= L, i.slice(L).forEach(({ image: e, square: t }) => h(e, t));
}, f = window.cardanoPress?.pacedGateway;
f && "IntersectionObserver" in window && b(f);
