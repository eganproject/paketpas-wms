"use client";

import { EmployeeFormPage } from "@/components/employees/employee-form";
import { EmptyState } from "@/components/ui/feedback";
import { useQueryState } from "@/hooks/use-query-state";

export default function EditEmployeePage() {
  const { id } = useQueryState();
  if (!id) return <EmptyState title="Karyawan tidak dipilih" description="Buka karyawan dari daftar Karyawan." />;
  return <EmployeeFormPage id={id} />;
}
