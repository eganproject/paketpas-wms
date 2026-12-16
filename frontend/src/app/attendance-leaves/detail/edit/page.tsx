"use client";

import { LeaveFormPage } from "@/components/attendance-leaves/leave-form";
import { EmptyState } from "@/components/ui/feedback";
import { useQueryState } from "@/hooks/use-query-state";

export default function EditLeavePage() {
  const { id, query } = useQueryState();
  if (!id) return <EmptyState title="Catatan tidak dipilih" description="Buka catatan dari daftar Izin, Sakit & Cuti." />;
  return <LeaveFormPage id={id} query={query} />;
}
