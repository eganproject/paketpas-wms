"use client";

import { ShiftFormPage } from "@/components/work-shifts/shift-form";
import { EmptyState } from "@/components/ui/feedback";
import { useQueryState } from "@/hooks/use-query-state";

export default function EditWorkShiftPage() {
  const { id } = useQueryState();
  if (!id) return <EmptyState title="Jam kerja tidak dipilih" description="Buka jam kerja dari daftar Jam Kerja." />;
  return <ShiftFormPage id={id} />;
}
