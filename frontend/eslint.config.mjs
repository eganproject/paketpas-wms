import nextVitals from "eslint-config-next/core-web-vitals";
import nextTs from "eslint-config-next/typescript";

const config = [
  ...nextVitals,
  ...nextTs,
  { ignores: [".next/**", "out/**", "node_modules/**", "next-env.d.ts"] },
  {
    rules: {
      "@typescript-eslint/no-explicit-any": "error",
      "react-hooks/set-state-in-effect": "off",
      // Build statis tanpa optimasi gambar (images.unoptimized): <img> biasa sudah tepat.
      "@next/next/no-img-element": "off",
      // /login, /logout dan /admin adalah halaman Laravel, bukan halaman Next.js,
      // jadi perlu muat ulang penuh.
      "@next/next/no-location-assign-relative-destination": "off",
    },
  },
];

export default config;
