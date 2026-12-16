"use client";

import { UserFormPage } from "@/components/users/user-form";
import { EmptyState } from "@/components/ui/feedback";
import { useQueryState } from "@/hooks/use-query-state";

export default function EditUserPage() {
  const { id } = useQueryState();
  if (!id) return <EmptyState title="Pengguna tidak dipilih" description="Buka pengguna dari daftar Pengguna." />;
  return <UserFormPage id={id} />;
}
