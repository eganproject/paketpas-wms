"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { BackLink } from "@/components/attendance/shared";
import { useDeleteUser } from "@/components/users/use-delete-user";
import { UserDetail, type UserShow } from "@/components/users/user-detail";
import { Button } from "@/components/ui/button";
import { EmptyState } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";

export default function UserShowPage() {
  const router = useRouter();
  const { id } = useQueryState();
  const { can, session } = useSession();
  const { data } = useAdminPage<UserShow>(id ? `/admin/users/${id}` : null);
  const { remove, isPending } = useDeleteUser(() => router.push("/users"));

  if (!id) return <EmptyState title="Pengguna tidak dipilih" description="Buka pengguna dari daftar Pengguna." />;
  const self = String(session?.user.id) === id;

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/users">Pengguna</BackLink>}
        title="Detail Pengguna"
        summary="Informasi lengkap akun dan hak akses yang dimiliki."
        actions={
          <>
            <Can ability="users.update">
              <Button asChild>
                <Link href={`/users/detail/edit?id=${id}`}>
                  <Icons.pencil /> Ubah
                </Link>
              </Button>
            </Can>
            {can("users.delete") && !self ? (
              <Button variant="danger-outline" loading={isPending} onClick={() => remove({ id: Number(id), name: data?.user.name ?? "ini" })}>
                <Icons.trash /> Hapus
              </Button>
            ) : null}
          </>
        }
      />
      <UserDetail id={id} variant="page" />
    </div>
  );
}
