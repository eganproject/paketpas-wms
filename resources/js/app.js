// Hanya untuk halaman Blade yang tersisa: login, unduh aplikasi.
// Halaman admin ada di tampilan Next.js (frontend/).
import './bootstrap';

import Alpine from 'alpinejs';
import initHints from './hints';

window.Alpine = Alpine;

initHints();

Alpine.start();
