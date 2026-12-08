<?php

namespace KimaiPlugin\WorkTimeLiteBundle\EventSubscriber;

use App\Event\ThemeEvent;
use KimaiPlugin\WorkTimeLiteBundle\Service\Settings;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Monteur-Modus fürs Handy: Leiste unten mit den wichtigsten Punkten,
 * aufgeräumter Kopfbereich, große Touch-Flächen.
 */
final class MobileNavSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
    )
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ThemeEvent::JAVASCRIPT => ['renderJavascript', 70],
        ];
    }

    public function renderJavascript(ThemeEvent $event): void
    {
        if (!$this->settings->bool('mobile_nav', true) || $this->security->getUser() === null) {
            return;
        }

        $today = $this->settings->bool('site_today', true);
        $items = [
            ['href' => $this->urlGenerator->generate($today ? 'wtl_today' : 'homepage'), 'icon' => $today ? 'fa-sun' : 'fa-home', 'label' => $today ? 'Heute' : 'Start', 'match' => $today ? '/worktime-lite/today' : '/dashboard'],
            ['href' => $this->urlGenerator->generate('wtl_site'), 'icon' => 'fa-hard-hat', 'label' => 'Baustellen', 'match' => '/worktime-lite/site'],
            ['href' => $this->urlGenerator->generate('timesheet_create'), 'icon' => 'fa-plus', 'label' => 'Zeit', 'match' => '/timesheet/create', 'fab' => true],
            ['href' => $this->urlGenerator->generate('timesheet'), 'icon' => 'fa-clock', 'label' => 'Zeiten', 'match' => '/timesheet'],
            ['href' => '#menu', 'icon' => 'fa-bars', 'label' => 'Mehr', 'match' => '#'],
        ];
        $config = json_encode($items, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        // ohne Stempeln: Start/Stopp- und "Neu starten"-Knöpfe oben am Handy ausblenden (unten gibt's + Zeit)
        $hideStamp = $this->settings->bool('today_stamp', false) ? '' : 'body.wtl-mobile .navbar .ticktac, body.wtl-mobile .navbar .recent-activities { display: none !important; }';

        $event->addContent(<<<HTML
<style>
@media (max-width: 991.98px) {
    /* iPhone: Abstand zu Statusleiste (oben) und Home-Leiste (unten), damit Knöpfe nicht in die Wisch-Gesten fallen */
    /* Platz unter dem Inhalt, damit nichts hinter der unteren Leiste verschwindet (body hat feste Höhe, deshalb auf .page-wrapper) */
    body.wtl-mobile .page-wrapper { padding-bottom: calc(104px + env(safe-area-inset-bottom)); }
    body.wtl-mobile .modal-dialog { margin-bottom: calc(96px + env(safe-area-inset-bottom)); }
    body.wtl-mobile .navbar-collapse.show { padding-bottom: calc(90px + env(safe-area-inset-bottom)); }
    body.wtl-mobile aside.navbar, body.wtl-mobile header.navbar { padding-top: calc(env(safe-area-inset-top) + 6px) !important; }
    .wtl-bottom-nav { position: fixed; left: 0; right: 0; bottom: 0; z-index: 1030; display: flex; align-items: stretch;
        background: var(--tblr-bg-surface, #fff); border-top: 1px solid var(--tblr-border-color, #e6e7e9);
        padding-bottom: max(env(safe-area-inset-bottom), 10px); box-shadow: 0 -2px 10px rgba(0,0,0,.06); }
    .wtl-bottom-nav a { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 2px;
        height: 62px; color: var(--tblr-secondary, #667382); text-decoration: none; font-size: .72rem; font-weight: 600; }
    .wtl-bottom-nav a i { font-size: 1.25rem; }
    .wtl-bottom-nav a.active { color: var(--tblr-primary, #206bc4); }
    .wtl-bottom-nav a.wtl-fab i { width: 52px; height: 52px; border-radius: 50%; display: flex; align-items: center; justify-content: center;
        background: #03a9f4; color: #fff; font-size: 1.5rem; margin-top: -26px; box-shadow: 0 3px 10px rgba(0,0,0,.25); }
    .wtl-bottom-nav a.wtl-fab { color: var(--tblr-body-color, #1d273b); }
    body.wtl-mobile .page-body { margin-top: .75rem !important; }
    body.wtl-mobile .float-help, body.wtl-mobile .btn-help-float, body.wtl-mobile a.help-float { display: none !important; }
    body.wtl-mobile .container-fluid, body.wtl-mobile .container-xl { padding-left: .6rem; padding-right: .6rem; }
    body.wtl-mobile .btn { min-height: 2.5rem; }
    {$hideStamp}
}
@media (min-width: 992px) { .wtl-bottom-nav { display: none; } }
.page-header.wtl-empty { display: none !important; }
</style>
<script>
(function () {
    var items = {$config};
    function build() {
        if (document.querySelector('.wtl-bottom-nav') || !document.querySelector('.navbar')) { return; }
        document.body.classList.add('wtl-mobile');
        var nav = document.createElement('nav');
        nav.className = 'wtl-bottom-nav d-print-none';
        var path = window.location.pathname, best = null;
        items.forEach(function (it, i) { if (it.match !== '#' && path.indexOf(it.match) !== -1 && (best === null || it.match.length > items[best].match.length)) { best = i; } });
        items.forEach(function (it, i) {
            var a = document.createElement('a');
            a.href = it.href;
            a.className = (it.fab ? 'wtl-fab ' : '') + (i === best ? 'active' : '');
            a.innerHTML = '<i class="fas ' + it.icon + '"></i><span>' + it.label + '</span>';
            if (it.href === '#menu') {
                a.addEventListener('click', function (e) {
                    e.preventDefault();
                    var t = document.querySelector('.navbar-toggler');
                    if (t) { t.click(); window.scrollTo({ top: 0, behavior: 'smooth' }); }
                });
            }
            nav.appendChild(a);
        });
        document.body.appendChild(nav);
        // leeren Seitenkopf ausblenden (nimmt am Handy nur Platz weg)
        document.querySelectorAll('.page-header').forEach(function (h) {
            if (h.textContent.trim() === '' && !h.querySelector('a, button, form, img')) { h.classList.add('wtl-empty'); }
        });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', build); } else { build(); }
})();

/* PDF-Ansicht am Handy: PDFs in einer Ebene mit „Zurück“-Knopf zeigen statt die App zu verlassen (Home-Bildschirm-App hat keinen Zurück-Knopf) */
(function () {
    var PDFJS = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js', WORKER = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js', lib = null;
    function mobile() { return window.matchMedia('(max-width: 991.98px)').matches; }
    function isPdf(a) {
        if (a.hasAttribute('data-wtl-pdf')) { return true; }
        if (a.hasAttribute('download') || a.hasAttribute('data-wtl-share') || !a.href || a.origin !== location.origin) { return false; }
        return /(\/pdf|\.pdf|\/circuits\/labels|\/protokoll)(\?|$)|[?&]pdf=1(&|$)/.test(a.pathname + a.search);
    }
    function load() {
        if (lib) { return Promise.resolve(lib); }
        return new Promise(function (ok, fail) {
            var sc = document.createElement('script'); sc.src = PDFJS;
            sc.onload = function () { lib = window.pdfjsLib; lib.GlobalWorkerOptions.workerSrc = WORKER; ok(lib); };
            sc.onerror = fail; document.head.appendChild(sc);
        });
    }
    var box = null;
    function close(fromPop) { if (!box) { return; } box.remove(); box = null; document.documentElement.style.overflow = ''; if (!fromPop && history.state && history.state.wtlPdf) { history.back(); } }
    window.addEventListener('popstate', function () { close(true); });
    function view(source, name, fallbackUrl) {
        close(true);
        box = document.createElement('div');
        box.style.cssText = 'position:fixed;inset:0;z-index:3000;background:#525659;display:flex;flex-direction:column;';
        box.innerHTML = '<div style="display:flex;gap:.5rem;align-items:center;padding:calc(env(safe-area-inset-top) + 8px) 10px 8px;background:#1d273b;color:#fff">'
            + '<button type="button" data-a="x" class="btn btn-primary" style="min-height:2.6rem"><i class="fas fa-chevron-left me-1"></i>Zurück</button>'
            + '<span style="flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:.9rem"></span>'
            + '<button type="button" data-a="s" class="btn" style="min-height:2.6rem" title="Teilen"><i class="fas fa-share-alt"></i></button>'
            + '<a data-a="d" class="btn" style="min-height:2.6rem" title="Speichern"><i class="fas fa-download"></i></a></div>'
            + '<div data-a="p" style="flex:1;overflow:auto;-webkit-overflow-scrolling:touch;padding:8px 6px calc(env(safe-area-inset-bottom) + 12px);text-align:center;color:#fff">PDF wird geladen …</div>';
        box.querySelector('span').textContent = name || 'PDF';
        document.body.appendChild(box);
        document.documentElement.style.overflow = 'hidden';
        history.pushState({wtlPdf: 1}, '');
        box.querySelector('[data-a=x]').onclick = function () { close(false); };
        var pages = box.querySelector('[data-a=p]');
        var blobP = (source instanceof Blob ? Promise.resolve(source) : (typeof source === 'string' ? fetch(source, {credentials: 'same-origin'}) : source).then(function (r) {
            var cd = r.headers.get('Content-Disposition') || '', m = cd.match(/filename\*=UTF-8''([^;]+)/i) || cd.match(/filename="?([^";]+)/i);
            if (m && !name) { name = decodeURIComponent(m[1]); box && (box.querySelector('span').textContent = name); }
            if (!r.ok || (r.headers.get('Content-Type') || '').indexOf('pdf') < 0) { throw new Error('kein PDF'); }
            return r.blob();
        }));
        blobP.then(function (blob) {
            var file = new File([blob], (name || 'Dokument.pdf').replace(/[\\/:*?"<>|]/g, ''), {type: 'application/pdf'}), url = URL.createObjectURL(blob);
            var d = box.querySelector('[data-a=d]'); d.href = url; d.download = file.name;
            box.querySelector('[data-a=s]').onclick = function () {
                if (navigator.canShare && navigator.canShare({files: [file]})) { navigator.share({files: [file], title: file.name}).catch(function () {}); } else { d.click(); }
            };
            return load().then(function (pdfjs) { return blob.arrayBuffer().then(function (buf) { return pdfjs.getDocument({data: buf}).promise; }); }).then(function (doc) {
                pages.textContent = '';
                var w = pages.clientWidth - 12, chain = Promise.resolve();
                for (var i = 1; i <= doc.numPages; i++) {
                    (function (n) { chain = chain.then(function () { return doc.getPage(n).then(function (pg) {
                        if (!box) { return; }
                        var v = pg.getViewport({scale: 1}), sc = w / v.width, dpr = Math.min(window.devicePixelRatio || 1, 2), vp = pg.getViewport({scale: sc * dpr});
                        var c = document.createElement('canvas'); c.width = vp.width; c.height = vp.height; c.style.cssText = 'width:' + (vp.width / dpr) + 'px;height:' + (vp.height / dpr) + 'px;background:#fff;margin:0 auto 8px;display:block;box-shadow:0 1px 4px rgba(0,0,0,.4)';
                        pages.appendChild(c);
                        return pg.render({canvasContext: c.getContext('2d'), viewport: vp}).promise;
                    }); }); })(i);
                }
                return chain;
            });
        }).catch(function () {
            if (!box) { return; }
            pages.innerHTML = 'Vorschau nicht möglich.' + (fallbackUrl ? '<br><a class="btn btn-primary mt-3" target="_blank" href="' + fallbackUrl + '">PDF öffnen</a>' : '');
        });
    }
    window.wtlPdfView = view;
    document.addEventListener('click', function (e) {
        var a = e.target.closest('a[href]');
        if (!a || !mobile() || e.defaultPrevented || !isPdf(a)) { return; }
        e.preventDefault(); e.stopPropagation();
        view(a.href, a.getAttribute('data-wtl-name') || '', a.href);
    }, true);
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f.hasAttribute || !f.hasAttribute('data-wtl-pdf') || !mobile() || (e.submitter && e.submitter.hasAttribute('data-wtl-nopdf'))) { return; }
        e.preventDefault();
        view(fetch(f.action || location.href, {method: 'POST', body: new FormData(f), credentials: 'same-origin'}), f.getAttribute('data-wtl-name') || '', null);
    }, true);
})();
</script>
HTML);
    }
}
