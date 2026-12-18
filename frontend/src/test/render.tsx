/**
 * Bantuan tes halaman: render dengan provider yang sama seperti aplikasi,
 * dengan fetch palsu yang menjawab per alamat Laravel.
 *
 *   mockApi({
 *     "/admin/products": { view: "admin.products.index", data: {...} },
 *   });
 *   renderPage(<ProductsPage />, { url: "/products" });
 */
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen } from "@testing-library/react";
import type { ReactElement } from "react";
import { vi } from "vitest";
import { SessionProvider } from "@/components/session";
import { ConfirmProvider } from "@/components/ui/confirm";
import { TooltipProvider } from "@/components/ui/tooltip";
import type { SessionData } from "@/lib/types";
import { setLocation } from "./navigation";

export type ApiHandler = unknown | ((request: { url: URL; method: string; body: unknown }) => unknown);

export interface ApiCall {
  method: string;
  path: string;
  search: URLSearchParams;
  body: unknown;
}

export function makeSession(overrides: Partial<SessionData> = {}, permissions: string[] = ["*"]): SessionData {
  return {
    user: { id: 1, name: "Admin Gudang", email: "admin@paketpas.test", initials: "AG", role: "Admin", is_super_admin: false, is_platform_admin: false },
    tenant: { id: 1, name: "Gudang Contoh", slug: "gudang-contoh" },
    permissions,
    billing: { status: "active", status_label: "Aktif", read_only: false, past_due: false, grace_ends_at: null },
    navigation: [],
    csrf_token: "token",
    ...overrides,
  } as SessionData;
}

/**
 * Pasang fetch palsu. Kunci = path Laravel tanpa query ("/admin/products"),
 * boleh diawali method ("DELETE /admin/products/5"). Path yang tidak
 * terdaftar dijawab 404 supaya tes gagal dengan jelas.
 * Izin "*" pada sesi berarti semua izin.
 */
export function mockApi(routes: Record<string, ApiHandler>, session: SessionData = makeSession()) {
  const calls: ApiCall[] = [];
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = new URL(String(input), "http://paketpas.local");
    const method = (init?.method ?? "GET").toUpperCase();
    let body: unknown = init?.body;
    if (typeof body === "string") {
      try {
        body = JSON.parse(body);
      } catch {
        /* biarkan teks */
      }
    }
    if (body instanceof FormData) {
      const realMethod = body.get("_method");
      calls.push({ method: typeof realMethod === "string" ? realMethod : method, path: url.pathname, search: url.searchParams, body });
    } else {
      calls.push({ method, path: url.pathname, search: url.searchParams, body });
    }

    if (url.pathname === "/admin/frontend/session") {
      const all = session.permissions.includes("*");
      return json(200, all ? { ...session, permissions: ALL_PERMISSIONS } : session);
    }

    const handler = routes[`${method} ${url.pathname}`] ?? (method === "GET" ? routes[url.pathname] : undefined);
    if (handler === undefined) {
      return json(404, { message: `Tidak ada mock untuk ${method} ${url.pathname}` });
    }
    const result = typeof handler === "function" ? (handler as (r: { url: URL; method: string; body: unknown }) => unknown)({ url, method, body }) : handler;
    if (result instanceof Response) return result;
    return json(200, result);
  });
  vi.stubGlobal("fetch", fetchMock);
  return { calls, fetchMock };
}

export function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });
}

/** Render halaman di dalam provider aplikasi pada alamat tertentu (tanpa /app). */
export function renderPage(ui: ReactElement, { url = "/" }: { url?: string } = {}) {
  setLocation(url);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity }, mutations: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <TooltipProvider>
        <SessionProvider>
          <ConfirmProvider>{ui}</ConfirmProvider>
        </SessionProvider>
      </TooltipProvider>
    </QueryClientProvider>,
  );
}

/** Daftar izin lengkap (sama dengan RolePermissionSeeder) untuk sesi "*". */
export const ALL_PERMISSIONS: string[] = ["adjustments.approve", "adjustments.create", "adjustments.delete", "adjustments.post", "adjustments.update", "adjustments.view", "approvals.view", "attendance-settings.update", "attendance-settings.view", "attendance.view", "billing.pay", "billing.view", "channels.connect", "channels.map", "channels.update", "channels.view", "corrections.create", "corrections.view", "dashboard.view", "disposals.approve", "disposals.create", "disposals.delete", "disposals.post", "disposals.view", "employees.create", "employees.delete", "employees.update", "employees.view", "fields.cost", "fields.profit", "fields.salary", "fields.selling_price", "hr-requests.approve", "hr-requests.view", "imports.cancel", "imports.create", "imports.view", "inbounds.approve", "inbounds.create", "inbounds.delete", "inbounds.export", "inbounds.post", "inbounds.update", "inbounds.view", "leaves.balances", "leaves.create", "leaves.delete", "leaves.types", "leaves.update", "leaves.view", "listing-studio.publish", "listing-studio.view", "loans.manage", "loans.view", "location-moves.create", "location-moves.view", "locations.manage", "locations.view", "lots.manage", "lots.view", "movements.export", "movements.view", "opnames.approve", "opnames.create", "opnames.delete", "opnames.export", "opnames.post", "opnames.update", "opnames.view", "outbounds.approve", "outbounds.create", "outbounds.delete", "outbounds.post", "outbounds.scan", "outbounds.update", "outbounds.view", "overtimes.create", "overtimes.view", "owner-reports.view", "payroll.approve", "payroll.manage", "payroll.settings", "payroll.view", "permissions.update", "permissions.view", "pick-batches.create", "pick-batches.pick", "pick-batches.view", "prices.update", "prices.view", "products.create", "products.delete", "products.import", "products.update", "products.view", "reimbursements.manage", "reimbursements.view", "reports.export", "reports.view", "returns.approve", "returns.create", "returns.delete", "returns.post", "returns.scan", "returns.update", "returns.view", "roles.create", "roles.delete", "roles.update", "roles.view", "schedules.update", "schedules.view", "settings.update", "settings.view", "settlements.update", "settlements.view", "stock-api-access.delete", "stock-api-access.update", "stock-api-access.view", "stock-forecast.export", "stock-forecast.view", "suppliers.create", "suppliers.delete", "suppliers.update", "suppliers.view", "transfers.create", "transfers.post", "transfers.view", "users.create", "users.delete", "users.update", "users.view", "warehouses.manage", "warehouses.view", "work-shifts.update", "work-shifts.view"];

/**
 * Pilih isi kolom Select (Radix): buka daftarnya lalu klik pilihannya.
 * `label` = teks pilihan yang terlihat.
 */
export async function chooseOption(user: { click: (element: Element) => Promise<void> }, trigger: Element, label: string | RegExp) {
  await user.click(trigger);
  await user.click(await screen.findByRole("option", { name: label }));
}
