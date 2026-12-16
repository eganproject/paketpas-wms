"use client";

import { LeaveFormPage } from "@/components/attendance-leaves/leave-form";
import { useQueryState } from "@/hooks/use-query-state";

export default function CreateLeavePage() {
  const { query } = useQueryState();
  return <LeaveFormPage id={null} query={query} />;
}
