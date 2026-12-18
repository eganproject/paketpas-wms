import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import ClaimsPage from "../page";
import ClaimDetailPage from "../detail/page";
import { mockApi, renderPage } from "@/test/render";

const meta = (total: number) => ({ current_page: 1, last_page: 1, per_page: 50, total, from: total ? 1 : null, to: total || null });
const account = { id: 1, name: "Toko Alfa", channel: "shopee" };

const claim = {
  id: 7,
  code: "KLM-202612-0001",
  type: "return_not_received",
  type_label: "Retur tidak kembali",
  party: "marketplace",
  party_label: "Marketplace",
  status: "draft",
  status_label: "Siapkan bukti",
  is_open: true,
  is_overdue: true,
  next_statuses: ["submitted", "cancelled"],
  channel_account_id: 1,
  channel_order_id: 3,
  channel_return_id: 4,
  return_receipt_id: null,
  shipment_order_id: null,
  external_order_id: "ORD-1",
  tracking_number: "RTR-1",
  courier: "J&T",
  external_claim_ref: null,
  incident_date: "2026-12-01",
  deadline_date: "2026-12-10",
  description: "Retur belum kembali.",
  claimed_amount: "100000",
  approved_amount: null,
  received_amount: null,
  received_date: null,
  resolution_note: null,
  submitted_at: null,
  resolved_at: null,
  created_at: "2026-12-11T10:00:00+07:00",
  attachments_count: 0,
  account,
};

const labels = {
  statusLabels: { draft: "Siapkan bukti", submitted: "Diajukan", approved: "Disetujui, dana belum masuk", rejected: "Ditolak", paid: "Dana diterima", cancelled: "Dibatalkan" },
  typeLabels: { return_not_received: "Retur tidak kembali", lost_in_transit: "Paket hilang di kurir" },
  partyLabels: { marketplace: "Marketplace", courier: "Kurir / ekspedisi" },
  kindLabels: { return_overdue: "Retur belum kembali", transit_overdue: "Paket tertahan di kurir", return_problem: "Retur kembali rusak / tidak sesuai" },
};

const indexData = (tab: "claims" | "candidates") => ({
  view: "admin.claims.index",
  flash: [],
  data: {
    tab,
    ...labels,
    ...(tab === "claims"
      ? { claims: { data: [claim], meta: meta(1) } }
      : {
          candidates: [
            {
              key: "transit_overdue:3",
              kind: "transit_overdue",
              kind_label: "Paket tertahan di kurir",
              id: 3,
              since: "2026-12-05T10:00:00+07:00",
              days: 13,
              account,
              external_order_id: "ORD-9",
              tracking_number: "RESI-9",
              courier: "SPX",
              detail: 'Masih "dikirim", belum sampai ke pembeli',
              document: null,
              estimated_value: 120000,
            },
          ],
        }),
    accounts: [account],
    candidateCounts: { return_overdue: 0, transit_overdue: 1, return_problem: 0 },
    summary: { open: 1, open_value: 100000, overdue: 1, due_soon: 0, received_value: 0, rejected: 0, counts: { draft: 1 } },
    settings: { return_overdue_days: 14, transit_overdue_days: 7 },
    canCreate: true,
    canResolve: true,
  },
});

describe("halaman Klaim", () => {
  it("menampilkan klaim yang lewat batas", async () => {
    mockApi({ "/admin/claims": indexData("claims") });
    renderPage(<ClaimsPage />, { url: "/claims" });
    expect((await screen.findAllByText("KLM-202612-0001")).length).toBeGreaterThan(0);
    expect(screen.getAllByText(/\(lewat\)/).length).toBeGreaterThan(0);
  });

  it("membuat klaim dari kejadian Perlu Diklaim", async () => {
    const { calls } = mockApi({
      "/admin/claims": indexData("candidates"),
      "/admin/claims/prefill": {
        view: "admin.claims.prefill",
        flash: [],
        data: {
          draft: {
            type: "lost_in_transit",
            party: "marketplace",
            channel_account_id: 1,
            channel_order_id: 3,
            external_order_id: "ORD-9",
            tracking_number: "RESI-9",
            courier: "SPX",
            incident_date: "2026-12-05",
            deadline_date: "2026-12-25",
            description: "Paket belum sampai.",
            claimed_amount: 120000,
          },
          items: [{ product_id: 5, description: "Kaos", quantity: 2, unit_value: 60000 }],
          products: [{ id: 5, sku: "KAOS", name: "Kaos", unit: "pcs" }],
          accounts: [account],
          typeLabels: labels.typeLabels,
          partyLabels: labels.partyLabels,
        },
      },
      "POST /admin/claims": { redirect: "/admin/claims/8", flash: { success: "Klaim dibuat." } },
    });
    const user = userEvent.setup();
    renderPage(<ClaimsPage />, { url: "/claims?tab=candidates" });
    expect((await screen.findAllByText("ORD-9")).length).toBeGreaterThan(0);
    await user.click(screen.getAllByRole("button", { name: "Buat klaim" })[0]);
    await waitFor(() => expect(calls.find((c) => c.path === "/admin/claims/prefill")?.search.get("kind")).toBe("transit_overdue"));
    expect(await screen.findByDisplayValue("RESI-9")).toBeInTheDocument();
    await user.click(screen.getAllByRole("button", { name: "Buat klaim" }).at(-1)!);
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/claims")).toBe(true));
    const body = calls.find((c) => c.method === "POST")?.body as FormData;
    expect(body.get("tracking_number")).toBe("RESI-9");
    expect(body.get("items[0][quantity]")).toBe("2");
    expect(body.get("claimed_amount")).toBe("120000");
  });
});

describe("detail klaim", () => {
  it("mencatat klaim sudah diajukan dengan nomor tiket", async () => {
    const { calls } = mockApi({
      "/admin/claims/7": {
        view: "admin.claims.show",
        flash: [],
        data: {
          claim: { ...claim, items: [{ id: 1, product_id: null, description: "Kaos", quantity: 2, unit_value: "50000" }], attachments: [], events: [] },
          order: { id: 3, external_order_id: "ORD-1", status: "returned", ordered_at: null, total_amount: "100000", recon: null },
          ...labels,
          accounts: [account],
          products: [],
          journal: null,
          canCreate: true,
          canResolve: true,
        },
      },
      "PUT /admin/claims/7/status": { redirect: "/admin/claims/7", flash: { success: "Diajukan." } },
    });
    const user = userEvent.setup();
    renderPage(<ClaimDetailPage />, { url: "/claims/detail?id=7" });
    expect(await screen.findByText(/Belum ada bukti\. Unggah/)).toBeInTheDocument();
    expect(screen.getByText(/sudah lewat/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Catat sudah diajukan" }));
    await user.type(screen.getByLabelText("No. tiket / banding"), "TKT-1");
    await user.click(screen.getByRole("button", { name: "Simpan" }));
    await waitFor(() => expect(calls.some((c) => c.method === "PUT")).toBe(true));
    expect(calls.find((c) => c.method === "PUT")?.body).toMatchObject({ status: "submitted", external_claim_ref: "TKT-1" });
  });
});
