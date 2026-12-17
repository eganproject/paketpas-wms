import { clsx, type ClassValue } from "clsx";
import { twMerge } from "tailwind-merge";

export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs));
}

/**
 * Cocokkan pencarian per kata, mis. "kaos merah l" menemukan
 * "Kaos Polos - Merah / L". Urutan kata tidak penting.
 */
export function matchesWords(text: string, term: string): boolean {
  const haystack = text.toLowerCase();
  return term
    .toLowerCase()
    .split(/\s+/)
    .filter(Boolean)
    .every((word) => haystack.includes(word));
}
