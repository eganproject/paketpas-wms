"use client";

import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { useState, type ReactNode } from "react";
import { Toaster } from "sonner";
import { TooltipProvider } from "@/components/ui/tooltip";
import { SessionProvider } from "./session";

export function Providers({ children }: { children: ReactNode }) {
  const [client] = useState(
    () =>
      new QueryClient({
        defaultOptions: {
          queries: {
            staleTime: 15_000,
            refetchOnWindowFocus: true,
            retry: (count, error) => {
              const status = (error as { status?: number }).status ?? 0;
              return status >= 500 && count < 1;
            },
          },
        },
      }),
  );

  return (
    <QueryClientProvider client={client}>
      <TooltipProvider delayDuration={300}>
        <SessionProvider>{children}</SessionProvider>
      </TooltipProvider>
      <Toaster position="top-center" richColors closeButton toastOptions={{ duration: 5000 }} />
    </QueryClientProvider>
  );
}
