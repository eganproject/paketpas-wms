"use client";

import { ModuleSettingsCard, SettingChanges, type ModuleData, type SettingChange } from "@/components/settings/module-settings";
import { Card } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";

interface SettingsIndex {
  modules: ModuleData[];
  changes: SettingChange[];
}

export default function ModuleSettingsPage() {
  const { data, error, refetch, isLoading } = useAdminPage<SettingsIndex>("/admin/settings");

  return (
    <div className="space-y-5">
      <PageHeader
        title="Pengaturan Modul"
        summary="Atur sendiri cara kerja setiap modul yang aktif di paket Anda. Perubahan langsung berlaku untuk semua pengguna."
      />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : !data.modules.length ? (
        <Card>
          <EmptyState title="Belum ada pengaturan" description="Tidak ada modul yang bisa diatur untuk akun Anda." />
        </Card>
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
          <div className="space-y-5 lg:col-span-2">
            {data.modules.map((module) => (
              <ModuleSettingsCard key={`${module.key}-${JSON.stringify(module.settings.map((s) => s.value))}`} module={module} />
            ))}
          </div>
          <div className="space-y-5">
            <SettingChanges changes={data.changes} />
          </div>
        </div>
      )}
    </div>
  );
}
