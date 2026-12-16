"use client";

import { RoleFormPage } from "@/components/roles/role-form";
import { EmptyState } from "@/components/ui/feedback";
import { useQueryState } from "@/hooks/use-query-state";

export default function EditRolePage() {
  const { id } = useQueryState();
  if (!id) return <EmptyState title="Peran tidak dipilih" description="Buka peran dari daftar Peran." />;
  return <RoleFormPage id={id} />;
}
