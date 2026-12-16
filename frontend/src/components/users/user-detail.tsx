"use client";

import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Alert, EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { useAdminPage } from "@/hooks/use-admin-page";
import { formatDate, formatRelative } from "@/lib/format";
import { ActiveBadge, Avatar, RoleBadge, groupPermissions, type UserData } from "./shared";

export interface UserShow {
  user: UserData;
}

/** Isi users/show.blade.php: profil + hak akses dari peran. */
export function UserDetail({ id, variant = "sheet" }: { id: string; variant?: "sheet" | "page" }) {
  const { data, error, refetch, isLoading } = useAdminPage<UserShow>(`/admin/users/${id}`);
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-3">
        <Skeleton className="h-24 w-full" />
        <Skeleton className="h-40 w-full" />
      </div>
    );
  }
  const user = data.user;
  const role = user.role;
  const profile = (
    <div>
      <div className="flex flex-col items-center text-center">
        <Avatar initials={user.initials} size="xl" />
        <h2 className="mt-4 text-lg font-semibold text-ink">{user.name}</h2>
        <p className="text-sm text-stone-500">{user.email}</p>
        <div className="mt-3 flex flex-wrap items-center justify-center gap-1.5">
          <ActiveBadge active={user.is_active} />
          {role ? <RoleBadge role={role} /> : null}
        </div>
      </div>
      <dl className="mt-6 space-y-4 border-t border-line pt-6 text-sm">
        {[
          { icon: Icons.phone, label: "Telepon", value: user.phone || "—" },
          { icon: Icons.calendar, label: "Bergabung", value: formatDate(user.created_at) },
          { icon: Icons.clock, label: "Terakhir masuk", value: user.last_login_at ? formatRelative(user.last_login_at) : "Belum pernah" },
        ].map(({ icon: Icon, label, value }) => (
          <div key={label} className="flex items-start justify-between gap-3">
            <dt className="flex items-center gap-2 text-stone-500">
              <Icon className="size-4 text-stone-300" aria-hidden="true" /> {label}
            </dt>
            <dd className="text-right font-medium text-ink">{value}</dd>
          </div>
        ))}
      </dl>
    </div>
  );

  const permissions = !role ? (
    <EmptyState icon={Icons.shield} title="Belum memiliki role" description="Tetapkan peran agar pengguna mendapatkan hak akses." />
  ) : role.is_super_admin ? (
    <Alert tone="info" title="Akses penuh">
      Peran super admin memiliki seluruh hak akses sistem secara otomatis.
    </Alert>
  ) : !role.permissions?.length ? (
    <EmptyState icon={Icons.key} title="Belum ada hak akses" description="Peran ini belum diberi hak akses apa pun." />
  ) : (
    <div className="space-y-5">
      {groupPermissions(role.permissions).map(([group, list]) => (
        <div key={group}>
          <p className="mb-2 text-xs text-stone-400">{group}</p>
          <div className="flex flex-wrap gap-1.5">
            {list.map((permission) => (
              <Badge key={permission.id} tone="neutral">
                <Icons.check className="size-3" aria-hidden="true" />
                {permission.name}
              </Badge>
            ))}
          </div>
        </div>
      ))}
    </div>
  );

  const title = `Hak Akses — ${role?.name ?? "Tanpa role"}`;
  const description = "Daftar hak akses yang diwarisi dari peran pengguna.";

  if (variant === "sheet") {
    return (
      <div className="space-y-6">
        {profile}
        <section className="space-y-3 border-t border-line pt-6">
          <div>
            <h3 className="text-[15px] font-semibold text-ink">{title}</h3>
            <p className="text-[13px] text-stone-500">{description}</p>
          </div>
          {permissions}
        </section>
      </div>
    );
  }

  return (
    <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
      <Card className="lg:col-span-1">
        <CardBody>{profile}</CardBody>
      </Card>
      <Card className="lg:col-span-2">
        <CardHeader title={title} description={description} />
        <CardBody>{permissions}</CardBody>
      </Card>
    </div>
  );
}
