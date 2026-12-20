/**
 * Animasi landing page: memunculkan elemen saat masuk layar, memberi bayangan
 * pada header setelah digulir, dan menghitung "Barang 1 dari 3" di layar HP.
 * Semua efek visualnya ada di resources/css/landing.css.
 */
const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

function revealOnScroll() {
    const targets = document.querySelectorAll('[data-reveal], .lp-steps, .lp-chart');

    if (reduceMotion || !('IntersectionObserver' in window)) {
        targets.forEach((el) => el.classList.add('is-visible'));
        return;
    }

    const observer = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (entry.isIntersecting) {
                entry.target.classList.add('is-visible');
                observer.unobserve(entry.target);
            }
        });
    }, { threshold: 0.15, rootMargin: '0px 0px -40px 0px' });

    targets.forEach((el) => observer.observe(el));
}

function headerShadow() {
    const header = document.querySelector('[data-header]');
    if (!header) return;

    const update = () => header.classList.toggle('is-scrolled', window.scrollY > 8);
    update();
    window.addEventListener('scroll', update, { passive: true });
}

function countLoops() {
    if (reduceMotion) return;

    document.querySelectorAll('[data-count-loop]').forEach((el) => {
        const values = el.dataset.countLoop.split(',');
        let i = 0;
        setInterval(() => {
            i = (i + 1) % values.length;
            el.textContent = values[i];
        }, 1100);
    });
}

function readingProgress() {
    const bar = document.querySelector('[data-progress]');
    if (!bar) return;

    const update = () => {
        const max = document.documentElement.scrollHeight - window.innerHeight;
        bar.style.width = `${max > 0 ? Math.min(100, (window.scrollY / max) * 100) : 0}%`;
    };
    update();
    window.addEventListener('scroll', update, { passive: true });
    window.addEventListener('resize', update);
}

function chapterNav() {
    const links = document.querySelectorAll('[data-chapter-link]');
    if (!links.length || !('IntersectionObserver' in window)) return;

    const observer = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (!entry.isIntersecting) return;
            links.forEach((link) => link.classList.toggle('is-active', link.dataset.chapterLink === entry.target.id));
        });
    }, { rootMargin: '-45% 0px -45% 0px' });

    document.querySelectorAll('[data-chapter]').forEach((el) => observer.observe(el));
}

/**
 * Paralaks: [data-parallax="0.2"] bergeser vertikal sebanding jaraknya dari
 * tengah layar (angka negatif = berlawanan arah), [data-parallax-x] bergeser
 * mendatar, dan [data-tilt-in] tegak dari posisi miring saat mendekati tengah.
 * Posisi dihitung dari elemen induk supaya geseran tidak memengaruhi ukurannya
 * sendiri. Layar sempit memakai geseran setengahnya.
 */
function parallax() {
    if (reduceMotion) return;

    const ys = [...document.querySelectorAll('[data-parallax]')];
    const xs = [...document.querySelectorAll('[data-parallax-x]')];
    const tilts = [...document.querySelectorAll('[data-tilt-in]')];
    if (!ys.length && !xs.length && !tilts.length) return;

    let queued = false;

    const update = () => {
        queued = false;
        const vh = window.innerHeight;
        const scale = window.innerWidth < 640 ? 0.5 : 1;

        ys.forEach((el) => {
            const rect = el.parentElement.getBoundingClientRect();
            if (rect.bottom < -vh || rect.top > vh * 2) return;
            const offset = (rect.top + rect.height / 2 - vh / 2) * parseFloat(el.dataset.parallax) * scale;
            el.style.transform = `translate3d(0, ${offset.toFixed(1)}px, 0)`;
        });

        xs.forEach((el) => {
            const rect = el.parentElement.getBoundingClientRect();
            if (rect.bottom < -vh || rect.top > vh * 2) return;
            const offset = (rect.top - vh / 2) * parseFloat(el.dataset.parallaxX);
            el.style.transform = `translate3d(${offset.toFixed(1)}px, 0, 0)`;
        });

        tilts.forEach((el) => {
            const rect = el.parentElement.getBoundingClientRect();
            const progress = Math.min(1, Math.max(0, 1 - (rect.top - vh * 0.15) / (vh * 0.6)));
            const angle = (1 - progress) * 16;
            el.style.transform = `rotateX(${angle.toFixed(2)}deg) scale(${(0.94 + progress * 0.06).toFixed(3)})`;
        });
    };

    const queue = () => {
        if (queued) return;
        queued = true;
        requestAnimationFrame(update);
    };

    update();
    window.addEventListener('scroll', queue, { passive: true });
    window.addEventListener('resize', queue);
}

revealOnScroll();
parallax();
headerShadow();
countLoops();
readingProgress();
chapterNav();
