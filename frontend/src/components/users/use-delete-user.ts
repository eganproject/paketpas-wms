"use client";

import { useConfirm } from "@/components/ui/confirm";
import { useAdminAction } from "@/hooks/use-admin-action";
import type { UserData } from "./shared";

/** Hapus pengguna dengan konfirmasi yang sama seperti Blade. `onDeleted` hanya bila tidak ditolak. */
export function useDeleteUser(onDeleted?: () => void) {
  const confirm = useConfirm();
  const action = useAdminAction({ followRedirect: false });
  const remove = async (user: Pick<UserData, "id" | "name">) => {
    const ok = await confirm({ title: "Hapus pengguna ini?", description: `Akun ${user.name} akan dihapus permanen dari sistem.`, confirmLabel: "Hapus", danger: true });
    if (!ok) return;
    action.mutate({ method: "DELETE", path: `/admin/users/${user.id}` }, { onSuccess: (result) => (result.flash?.error ? undefined : onDeleted?.()) });
  };
  return { remove, isPending: action.isPending };
}
