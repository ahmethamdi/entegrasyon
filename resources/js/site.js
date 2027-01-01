// Tanıtım sitesi: menü, açılış videosu, kaydırıcı. Panel JS'i (Vue) bu sayfalara YÜKLENMEZ.
//
// İLKE: JS çalışmasa da site eksiksiz okunur. Menü bağlantıları alt
// bilgide de var. Kaydırınca beliren animasyon BİLEREK yok (kurumsal
// tasarım kararı, 9 Ekim 2026): içerik ilk boyamada yerinde durur.

function setupMenu() {
    const button = document.querySelector('[data-menu-button]');
    const menu = document.getElementById('mobil-menu');

    if (!button || !menu) {
        return;
    }

    const iconOpen = button.querySelector('[data-icon-open]');
    const iconClose = button.querySelector('[data-icon-close]');

    function setOpen(open) {
        menu.hidden = !open;
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
        button.setAttribute('aria-label', (open ? button.dataset.labelClose : button.dataset.labelOpen) ?? '');
        iconOpen?.toggleAttribute('hidden', open);
        iconClose?.toggleAttribute('hidden', !open);
        // Menü açıkken arkadaki sayfa kaymasın.
        document.documentElement.style.overflow = open ? 'hidden' : '';
    }

    button.addEventListener('click', () => setOpen(menu.hidden));

    // Escape kapatır ve odak düğmeye döner: klavye kullanıcısı menüde sıkışmasın.
    document.addEventListener('keydown', (event) => {
        if (!menu.hidden && event.key === 'Escape') {
            setOpen(false);
            button.focus();
        }
    });

    // Aynı sayfadaki çapaya (/#sss) gidilince menü açık kalmasın.
    menu.addEventListener('click', (event) => {
        if (event.target.closest('a')) {
            setOpen(false);
        }
    });

    // Ekran genişleyip masaüstü gezinmesi görününce menü kendiliğinden kapanır;
    // yoksa kilitli kaydırma geniş ekranda takılı kalırdı.
    window.matchMedia('(min-width: 72rem)').addEventListener('change', (query) => {
        if (query.matches && !menu.hidden) {
            setOpen(false);
        }
    });
}

// Ana sayfa açılış videosu. Kare zaten <picture> ile boyandı; video ancak
// sayfa yüklendikten sonra iner. Hareket azaltma ya da veri tasarrufu
// istenmişse hiç inmez ve kare kalır.
function setupHeroVideo() {
    const hero = document.querySelector('[data-acilis]');
    const video = hero?.querySelector('video');
    const button = hero?.querySelector('[data-acilis-dur]');

    if (!video || !button || window.matchMedia('(prefers-reduced-motion: reduce)').matches || navigator.connection?.saveData) {
        return;
    }

    let userPaused = false;

    const start = () => {
        video.src = window.matchMedia('(max-width: 47.99rem)').matches ? video.dataset.dar : video.dataset.genis;
        video.muted = true;
        video.addEventListener('playing', () => {
            video.dataset.hazir = '';
            button.hidden = false;
        }, { once: true });
        // Tarayıcı otomatik oynatmayı reddederse kare kalır.
        video.play().catch(() => {});
    };

    const show = (paused) => {
        button.toggleAttribute('data-durdu', paused);
        button.setAttribute('aria-label', paused ? button.dataset.oynat : button.dataset.durdur);
    };

    button.addEventListener('click', () => {
        userPaused = !video.paused;
        show(userPaused);
        userPaused ? video.pause() : video.play().catch(() => {});
    });

    // Ekrandan çıkınca çözme işi dursun; kullanıcı durdurduysa geri açılmaz.
    new IntersectionObserver(([entry]) => {
        if (!video.src || userPaused) {
            return;
        }
        entry.isIntersecting ? video.play().catch(() => {}) : video.pause();
    }).observe(hero);

    document.readyState === 'complete' ? start() : window.addEventListener('load', start, { once: true });
}

// Kaydırıcı: kaydırma tarayıcının kendisi (dokunma, tekerlek, klavye). JS
// yalnız okları ve sekmeleri açar; kendiliğinden kaymaz.
function setupSliders() {
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)');

    document.querySelectorAll('[data-kaydir]').forEach((root) => {
        const track = root.querySelector('[data-kaydir-iz]');
        const arrows = root.querySelector('[data-kaydir-oklar]');
        const tabs = root.querySelector('[data-kaydir-sekmeler]');
        const prev = arrows?.querySelector('[data-kaydir-geri]');
        const next = arrows?.querySelector('[data-kaydir-ileri]');
        const slides = [...track.children];

        const offset = (i) => slides[i].offsetLeft - slides[0].offsetLeft;
        const max = () => track.scrollWidth - track.clientWidth;
        const go = (left) => track.scrollTo({ left, behavior: calm.matches ? 'auto' : 'smooth' });
        const current = () => slides.reduce((best, _, i) => (Math.abs(offset(i) - track.scrollLeft) < Math.abs(offset(best) - track.scrollLeft) ? i : best), 0);
        // Büyük slaytta birer, küçük kartlarda görünen kadar ilerler.
        const step = () => Math.max(1, Math.floor(track.clientWidth / (slides[1]?.offsetLeft - slides[0].offsetLeft || track.clientWidth)) - 1);

        const update = () => {
            arrows.hidden = max() < 8;
            prev.disabled = track.scrollLeft < 8;
            next.disabled = track.scrollLeft > max() - 8;
            const active = next.disabled ? slides.length - 1 : current();
            tabs?.querySelectorAll('button').forEach((tab, i) => (i === active ? tab.setAttribute('aria-current', 'true') : tab.removeAttribute('aria-current')));
        };

        prev.addEventListener('click', () => go(offset(Math.max(0, current() - step()))));
        next.addEventListener('click', () => go(offset(Math.min(slides.length - 1, current() + step()))));
        tabs?.addEventListener('click', (event) => {
            const tab = event.target.closest('[data-kaydir-git]');
            if (tab) {
                go(offset(Number(tab.dataset.kaydirGit)));
            }
        });
        if (tabs) {
            tabs.hidden = false;
        }

        let frame = 0;
        const queue = () => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(update);
        };
        track.addEventListener('scroll', queue, { passive: true });
        new ResizeObserver(queue).observe(track);
        update();
    });
}

// Mega menü: düğme tıklamayla açar/kapatır (dokunmatik + klavye), Escape
// kapatır. Hover/odakla açılma CSS'te; JS yoksa da menü çalışır.
function setupMega() {
    const items = [...document.querySelectorAll('[data-mega]')];

    const closeAll = (except) => items.forEach((item) => {
        if (item !== except) {
            item.dataset.open = 'false';
            item.querySelector('[data-mega-button]')?.setAttribute('aria-expanded', 'false');
        }
    });

    items.forEach((item) => {
        const button = item.querySelector('[data-mega-button]');

        button?.addEventListener('click', () => {
            const open = item.dataset.open !== 'true';
            closeAll(item);
            item.dataset.open = open ? 'true' : 'false';
            // Tıklayarak kapatılan panel hover yüzünden açık kalmasın.
            item.dataset.closed = open ? 'false' : 'true';
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
        });

        item.addEventListener('mouseleave', () => {
            item.dataset.closed = 'false';
        });

        // Klavye: odak öğeden çıkınca panel yeniden açılabilir olur.
        item.addEventListener('focusout', (event) => {
            if (!item.contains(event.relatedTarget)) {
                item.dataset.closed = 'false';
                item.dataset.open = 'false';
                button?.setAttribute('aria-expanded', 'false');
            }
        });
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            // Tıklamayla, odakla ya da hover'la açılmış olabilir; üçünde de kapanır.
            const open = items.find((item) => item.dataset.open === 'true' || item.matches(':focus-within, :hover'));
            closeAll(null);
            if (open) {
                const focused = open.contains(document.activeElement);
                // Odak düğmeye dönünce `:focus-within` paneli geri açmasın.
                open.dataset.closed = 'true';
                if (focused) {
                    open.querySelector('[data-mega-button]')?.focus();
                }
            }
        }
    });

    document.addEventListener('click', (event) => {
        if (!event.target.closest('[data-mega]')) {
            closeAll(null);
        }
    });
}

// Dil listesi <details>'dir; burada yalnız dışarı tıklama ve Escape kapatır.
function setupLanguage() {
    const list = document.querySelector('[data-dil]');

    document.addEventListener('click', (event) => {
        if (list?.open && !list.contains(event.target)) {
            list.open = false;
        }
    });

    document.addEventListener('keydown', (event) => {
        if (list?.open && event.key === 'Escape') {
            list.open = false;
            list.querySelector('summary').focus();
        }
    });
}

setupMenu();
setupLanguage();
setupMega();
setupHeroVideo();
setupSliders();
