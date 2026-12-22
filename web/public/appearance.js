// The device's appearance before the first paint (src/domain/appearance.ts):
// index.html loads this as a blocking script in <head>, a file rather than an
// inline script so the Content-Security-Policy needs no hash for it. It reads
// the localStorage mirror of db/preferences.ts's stored choice synchronously,
// so an explicit light or dark never flashes the other first. Auto sets nothing and
// leaves index.css to follow the system. Blocked storage reads as auto.
try {
  var appearance = localStorage.getItem("clintra.appearance");
  if (appearance === "light" || appearance === "dark") {
    document.documentElement.setAttribute("data-theme", appearance);
  }
} catch (error) {}
