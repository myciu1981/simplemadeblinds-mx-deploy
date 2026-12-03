// Google Analytics 4, property "simplemadeblinds.mx" (account 23264490,
// measurement ID G-69S24CG7QX).
//
// Google's install snippet, moved into a file so the page needs no inline
// script (the Content Security Policy allows scripts from this domain and from
// googletagmanager.com only).
//
// It runs on the live domain only: not on localhost, not on the review copy.
// script/prerender.mjs leaves the <script> tag out of preview builds as well.
(function () {
  if (location.hostname !== "simplemadeblinds.mx") return;
  var ID = "G-69S24CG7QX";
  window.dataLayer = window.dataLayer || [];
  window.gtag = function () {
    window.dataLayer.push(arguments);
  };
  window.gtag("js", new Date());
  window.gtag("config", ID);
  var s = document.createElement("script");
  s.async = true;
  s.src = "https://www.googletagmanager.com/gtag/js?id=" + ID;
  document.head.appendChild(s);
})();
