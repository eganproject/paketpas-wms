"use client";

import { useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import { Checkbox, Input } from "@/components/ui/input";

export interface LocationValues extends Record<string, unknown> {
  name: string;
  radius_meters: string;
  coordinates: string;
  is_active: boolean;
}

/** Isian lokasi absen (_location-fields.blade.php), termasuk tombol "Lokasi saya". */
export function LocationFields({
  values,
  set,
  error,
}: {
  values: LocationValues;
  set: <K extends keyof LocationValues>(key: K, value: LocationValues[K]) => void;
  error: (key: string) => string | undefined;
}) {
  const [locating, setLocating] = useState(false);
  const [geoError, setGeoError] = useState("");

  const useMine = () => {
    if (!navigator.geolocation) {
      setGeoError("Browser ini tidak bisa membaca lokasi.");
      return;
    }
    setLocating(true);
    setGeoError("");
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        set("coordinates", `${pos.coords.latitude.toFixed(7)}, ${pos.coords.longitude.toFixed(7)}`);
        setLocating(false);
      },
      () => {
        setGeoError("Lokasi tidak bisa dibaca. Izinkan akses lokasi di browser.");
        setLocating(false);
      },
      { enableHighAccuracy: true, timeout: 15000 },
    );
  };

  return (
    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
      <Field label="Nama lokasi" error={error("name")} required>
        <Input value={values.name} onChange={(e) => set("name", e.target.value)} maxLength={120} />
      </Field>
      <Field label="Radius (meter)" hint="Absen dari HP ditolak kalau posisi karyawan lebih jauh dari ini." error={error("radius_meters")} required>
        <Input type="number" min={20} max={5000} inputMode="numeric" value={values.radius_meters} onChange={(e) => set("radius_meters", e.target.value)} />
      </Field>
      <Field
        label="Titik koordinat"
        className="sm:col-span-2"
        required
        error={error("coordinates") ?? error("latitude") ?? error("longitude") ?? (geoError || undefined)}
        hint="Tempel dari Google Maps (klik kanan titik gudang › salin koordinat), atau pakai lokasi perangkat ini saat berada di gudang."
      >
        <Input value={values.coordinates} onChange={(e) => set("coordinates", e.target.value)} className="font-mono" placeholder="-7.2575, 112.7521" />
      </Field>
      <div className="-mt-1 sm:col-span-2">
        <Button type="button" variant="secondary" size="sm" onClick={useMine} loading={locating}>
          <Icons.mapPin /> {locating ? "Membaca..." : "Lokasi saya"}
        </Button>
      </div>
      <div className="sm:col-span-2">
        <Checkbox checked={values.is_active} onChange={(e) => set("is_active", e.target.checked)} label="Aktif" />
        {error("is_active") ? (
          <p role="alert" className="mt-1 text-xs font-medium text-red-600">
            {error("is_active")}
          </p>
        ) : null}
      </div>
    </div>
  );
}
