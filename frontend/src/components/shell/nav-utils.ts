import { adminToApp, APP_BASE } from "@/lib/routes";
import type { NavItem, NavSection, NavTab } from "@/lib/types";

/** Alamat app (tanpa query) untuk sebuah href menu admin. */
export function navAppPath(href: string): string {
  const app = adminToApp(href) ?? href;
  return app.split("?")[0];
}

function matches(current: string, target: string): number {
  if (target === APP_BASE) return current === APP_BASE ? APP_BASE.length : -1;
  if (current === target || current.startsWith(`${target}/`)) return target.length;
  return -1;
}

export interface ActiveNav {
  section: NavSection | null;
  item: NavItem | null;
  tab: NavTab | null;
}

/** Menu & tab yang sedang dibuka: kecocokan awalan terpanjang. */
export function findActive(sections: NavSection[], currentAppPath: string): ActiveNav {
  let best: ActiveNav & { score: number } = { section: null, item: null, tab: null, score: -1 };
  for (const section of sections) {
    for (const item of section.items) {
      const pages = item.tabs.length ? item.tabs : [{ ...item, create: item.create } as NavTab];
      for (const page of pages) {
        const score = matches(currentAppPath, navAppPath(page.href));
        if (score > best.score) {
          best = { section, item, tab: item.tabs.length ? page : null, score };
        }
      }
    }
  }
  return { section: best.section, item: best.item, tab: best.tab };
}
