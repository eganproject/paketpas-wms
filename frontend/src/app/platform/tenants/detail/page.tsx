"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { TenantDetail, type TenantShow } from "@/components/platform/tenant-detail";
import { useSession } from "@/components/session";
import { EmptyState } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";

export default function PlatformTenantDetailPage() {
  const { id } = useQueryState();
  const { session } = useSession();
  // Kueri yang sama dengan TenantDetail, jadi tidak dobel ambil data.
  const { data } = useAdminPage<TenantShow>(id && session?.user.is_platform_admin !== false ? `/admin/platform/tenants/${id}` : null);

  if (session && !session.user.is_platform_admin) {
    return <EmptyState icon={Icons.lock} title="Khusus admin platform" description="Halaman ini hanya untuk admin platform Paketpas." />;
  }
  if (!id) {
    return <EmptyState title="Klien tidak dipilih" description="Buka klien dari daftar Klien." />;
  }

  const tenant = data?.tenant;
  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/platform/tenants" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Klien
          </Link>
        }
        title={tenant?.name ?? "Memuat…"}
        summary={tenant ? [tenant.business_type, tenant.city, tenant.contact_name ? `PIC ${tenant.contact_name}` : null].filter(Boolean).join(" · ") || "Profil belum diisi" : null}
      />
      <TenantDetail id={id} />
    </div>
  );
}
