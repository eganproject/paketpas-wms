"use client";

import { PositionFormPage } from "@/components/job-positions/position-form";
import { EmptyState } from "@/components/ui/feedback";
import { useQueryState } from "@/hooks/use-query-state";

export default function EditJobPositionPage() {
  const { id } = useQueryState();
  if (!id) return <EmptyState title="Jabatan tidak dipilih" description="Buka jabatan dari daftar Jabatan." />;
  return <PositionFormPage id={id} />;
}
