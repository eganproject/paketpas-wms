/** Bentuk jawaban jembatan Laravel (App\Http\Middleware\NextFrontendResponses). */

export type Flash = Partial<Record<"success" | "error" | "status" | "warning" | "info", string>> & Record<string, unknown>;

export interface ViewResponse<T> {
  view: string;
  data: T;
  flash: Flash;
}

export interface RedirectResponse {
  redirect: string;
  flash: Flash;
}

export type ValidationErrors = Record<string, string[]>;

export interface PaginationMeta {
  current_page: number;
  last_page?: number;
  per_page: number;
  total?: number;
  from: number | null;
  to: number | null;
  has_more?: boolean;
}

export interface Paginated<T> {
  data: T[];
  meta: PaginationMeta;
}

export interface NavTab {
  label: string;
  icon: string;
  href: string;
  badge: number | null;
  /** Kata kunci tab ini saja (Ctrl K); kata kunci menu induk ada di NavItem. */
  keywords?: string;
  create: string | null;
}

export interface NavItem {
  label: string;
  icon: string;
  href: string;
  badge: number | null;
  keywords: string;
  create: string | null;
  tabs: NavTab[];
}

export interface NavSection {
  key: string;
  label: string | null;
  icon: string | null;
  items: NavItem[];
}

export interface SessionData {
  user: {
    id: number;
    name: string;
    email: string;
    initials: string;
    role: string | null;
    is_super_admin: boolean;
    is_platform_admin: boolean;
  };
  tenant: { id: number; name: string; slug: string } | null;
  permissions: string[];
  billing: {
    status: string;
    status_label: string;
    read_only: boolean;
    past_due: boolean;
    grace_ends_at: string | null;
  } | null;
  /** Modul per paket (mis. Absensi & Karyawan) dan statusnya untuk klien ini. */
  modules?: SessionModule[];
  /** Pengaturan Modul yang berlaku: kunci lengkap => nilai. */
  settings?: Record<string, boolean | number | string | null>;
  module_override_labels?: Record<ModuleOverride, string>;
  navigation: NavSection[];
  csrf_token: string;
}

export type ModuleOverride = "plan" | "on" | "off";

export interface SessionModule {
  code: string;
  label: string;
  description: string;
  enabled: boolean;
  /** Kode modul lain yang harus terbuka juga (mis. penggajian butuh absensi). */
  requires?: string[];
}

export type Id = number | string;
