"use client";

import { useState, type FormEvent } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { ATTENDANCE_METHODS } from "@/components/attendance/shared";
import { LocationFields, type LocationValues } from "@/components/attendance-settings/location-fields";
import { Alert, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { formatNumber, formatRelative } from "@/lib/format";

interface Location {
  id: number;
  name: string;
  latitude: string | number;
  longitude: string | number;
  radius_meters: number;
  is_active: boolean;
}

interface Device {
  id: number;
  name: string;
  serial_number: string;
  is_active: boolean;
  last_seen_at: string | null;
  is_online: boolean | null;
  today_count: number;
}

interface SettingsIndex {
  locations: Location[];
  devices: Device[];
  unmatchedPins: Array<{ machine_pin: string; total: number; last_at: string | null }>;
  requireSelfie: boolean;
  allowOutside: boolean;
  defaultMethod: string;
  serverHost: string;
  serverPort: number;
  serverSecure: boolean;
}

const NEW_LOCATION: LocationValues = { name: "Gudang", radius_meters: "100", coordinates: "", is_active: true };

export default function AttendanceSettingsPage() {
  const { can } = useSession();
  const canEdit = can("attendance-settings.update");
  const { data, error, refetch, isLoading } = useAdminPage<SettingsIndex>("/admin/attendance-settings");

  return (
    <div className="space-y-5">
      <PageHeader title="Lokasi & Mesin Absen" summary="Tempat absen lewat HP diperbolehkan, mesin fingerprint yang terhubung, dan aturan absen." />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
          <div className="space-y-5 lg:col-span-2">
            <LocationsCard locations={data.locations} canEdit={canEdit} />
            <DevicesCard devices={data.devices} unmatched={data.unmatchedPins} canEdit={canEdit} />
          </div>
          <div className="space-y-5">
            <RulesCard key={`${data.requireSelfie}-${data.allowOutside}-${data.defaultMethod}`} data={data} canEdit={canEdit} />
            <Card>
              <CardHeader title="Cara Menghubungkan Mesin" />
              <CardBody>
                <ol className="list-decimal space-y-2 pl-4 text-sm text-stone-600">
                  <li>
                    Daftarkan nomor seri mesin di halaman ini (ada di stiker belakang mesin, atau menu <b>System Info</b>).
                  </li>
                  <li>
                    Di mesin, buka <b>Menu › Comm › Cloud Server Setting</b>.
                  </li>
                  <li>
                    Alamat server: <span className="font-mono text-xs text-ink">{data.serverHost}</span>, port <b>{data.serverPort}</b>
                    {data.serverSecure ? ", aktifkan HTTPS" : ", HTTPS mati"}. Mode proxy: mati.
                  </li>
                  <li>
                    Daftarkan sidik jari karyawan di mesin, lalu isi <b>PIN</b> (ID User di mesin) di data karyawan.
                  </li>
                  <li>
                    Status mesin di atas berubah jadi <b>Online</b> dalam 1 menit.
                  </li>
                </ol>
              </CardBody>
            </Card>
          </div>
        </div>
      )}
    </div>
  );
}

/* ----------------------------------------------------------- lokasi -- */

function mapUrl(location: Location) {
  const lat = Number(location.latitude);
  const lng = Number(location.longitude);
  const pad = Math.max(0.002, (location.radius_meters / 111000) * 2.5);
  return `https://www.openstreetmap.org/export/embed.html?bbox=${lng - pad},${lat - pad},${lng + pad},${lat + pad}&layer=mapnik&marker=${lat},${lng}`;
}

function LocationsCard({ locations, canEdit }: { locations: Location[]; canEdit: boolean }) {
  const [adding, setAdding] = useState(false);
  const showForm = canEdit && (adding || locations.length === 0);
  return (
    <Card>
      <CardHeader title="Lokasi Absen lewat HP" description="Absen dari HP hanya diterima dalam radius salah satu lokasi aktif." />
      <CardBody className="space-y-4">
        {locations.length ? (
          locations.map((location) => <LocationItem key={`${location.id}-${location.latitude}-${location.longitude}-${location.radius_meters}-${location.is_active}-${location.name}`} location={location} canEdit={canEdit} />)
        ) : (
          <Alert tone="warning">Belum ada lokasi. Karyawan belum bisa absen dari HP sampai lokasi gudang ditambahkan.</Alert>
        )}
        {canEdit ? (
          showForm ? (
            <NewLocationForm onDone={() => setAdding(false)} />
          ) : (
            <Button variant="secondary" onClick={() => setAdding(true)}>
              <Icons.plus /> Tambah Lokasi
            </Button>
          )
        ) : null}
      </CardBody>
    </Card>
  );
}

function NewLocationForm({ onDone }: { onDone: () => void }) {
  const form = useForm<LocationValues>(NEW_LOCATION);
  const action = useAdminAction({ followRedirect: false });
  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "POST", path: "/admin/attendance-settings/locations", body: form.values },
      {
        onSuccess: () => {
          form.reset(NEW_LOCATION);
          onDone();
        },
        onError: (e) => form.setErrors(e.errors),
      },
    );
  };
  return (
    <form onSubmit={submit} noValidate className="space-y-3 rounded-xl border border-dashed border-stone-300 p-4">
      <p className="text-sm font-semibold text-ink">Lokasi baru</p>
      <LocationFields values={form.values} set={form.set} error={form.error} />
      <div className="flex justify-end">
        <Button type="submit" loading={action.isPending}>
          <Icons.check /> Simpan Lokasi
        </Button>
      </div>
    </form>
  );
}

function LocationItem({ location, canEdit }: { location: Location; canEdit: boolean }) {
  const [editing, setEditing] = useState(false);
  const confirm = useConfirm();
  const action = useAdminAction({ followRedirect: false });
  const initial: LocationValues = {
    name: location.name,
    radius_meters: String(location.radius_meters),
    coordinates: `${location.latitude}, ${location.longitude}`,
    is_active: location.is_active,
  };
  const form = useForm<LocationValues>(initial);

  const save = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "PUT", path: `/admin/attendance-settings/locations/${location.id}`, body: form.values },
      { onSuccess: () => setEditing(false), onError: (e) => form.setErrors(e.errors) },
    );
  };

  const remove = async () => {
    const ok = await confirm({ title: "Hapus lokasi ini?", description: `Absen HP di sekitar ${location.name} tidak diterima lagi.`, confirmLabel: "Hapus", danger: true });
    if (ok) action.mutate({ method: "DELETE", path: `/admin/attendance-settings/locations/${location.id}` });
  };

  return (
    <div className="rounded-xl border border-line p-4">
      <div className="grid grid-cols-1 gap-4 md:grid-cols-5">
        <iframe className="h-44 w-full rounded-lg border border-line md:col-span-2" loading="lazy" title={`Peta ${location.name}`} src={mapUrl(location)} />
        <div className="md:col-span-3">
          {editing ? (
            <form onSubmit={save} noValidate className="space-y-3">
              <LocationFields values={form.values} set={form.set} error={form.error} />
              <div className="flex justify-end gap-2">
                <Button
                  type="button"
                  variant="secondary"
                  onClick={() => {
                    form.reset(initial);
                    setEditing(false);
                  }}
                >
                  Batal
                </Button>
                <Button type="submit" loading={action.isPending}>
                  <Icons.check /> Simpan
                </Button>
              </div>
            </form>
          ) : (
            <div className="flex items-start justify-between gap-2">
              <div className="min-w-0">
                <p className="flex flex-wrap items-center gap-2 text-sm font-semibold text-ink">
                  {location.name}
                  <Badge tone={location.is_active ? "success" : "danger"}>{location.is_active ? "Aktif" : "Nonaktif"}</Badge>
                </p>
                <p className="mt-1 font-mono text-xs text-stone-500">
                  {location.latitude}, {location.longitude}
                </p>
                <p className="mt-1 text-sm text-stone-700">
                  Radius <b>{formatNumber(location.radius_meters)} m</b>
                </p>
                <a
                  href={`https://www.google.com/maps?q=${location.latitude},${location.longitude}`}
                  target="_blank"
                  rel="noopener"
                  className="mt-2 inline-flex items-center gap-1 text-xs font-medium text-sky-700 hover:underline"
                >
                  <Icons.external className="size-3.5" aria-hidden="true" />
                  Buka di Google Maps
                </a>
              </div>
              {canEdit ? (
                <div className="flex items-center gap-1">
                  <Button variant="ghost" size="icon-sm" aria-label={`Ubah lokasi ${location.name}`} title="Ubah" onClick={() => setEditing(true)}>
                    <Icons.pencil />
                  </Button>
                  <Button variant="ghost" size="icon-sm" aria-label={`Hapus lokasi ${location.name}`} title="Hapus" onClick={remove}>
                    <Icons.trash />
                  </Button>
                </div>
              ) : null}
            </div>
          )}
        </div>
      </div>
    </div>
  );
}

/* ------------------------------------------------------------ mesin -- */

function DeviceStatus({ device }: { device: Device }) {
  if (!device.is_active) return <Badge tone="neutral">Nonaktif</Badge>;
  if (device.is_online) return <Badge tone="success">Online</Badge>;
  if (device.last_seen_at) return <Badge tone="danger">Offline</Badge>;
  return <Badge tone="warning">Belum terhubung</Badge>;
}

function DevicesCard({ devices, unmatched, canEdit }: { devices: Device[]; unmatched: SettingsIndex["unmatchedPins"]; canEdit: boolean }) {
  return (
    <Card>
      <CardHeader title="Mesin Fingerprint" description="Mesin ZKTeco yang mendukung Cloud Server / ADMS (misalnya X100-C, SpeedFace, MB-series)." />
      <CardBody className="space-y-4">
        {devices.length === 0 ? (
          <p className="text-sm text-stone-500">Belum ada mesin terdaftar.</p>
        ) : (
          <ul className="divide-y divide-line rounded-xl border border-line">
            {devices.map((device) => (
              <DeviceItem key={`${device.id}-${device.name}-${device.serial_number}-${device.is_active}`} device={device} canEdit={canEdit} />
            ))}
          </ul>
        )}

        {canEdit ? <NewDeviceForm /> : null}

        {unmatched.length ? (
          <Alert tone="warning" title="PIN mesin yang belum terhubung ke karyawan">
            <p className="text-xs">Tap dari PIN ini tersimpan, tapi belum masuk absensi siapa pun. Isi PIN-nya di data karyawan, tap lamanya langsung ikut tersambung.</p>
            <div className="mt-2 flex flex-wrap gap-2">
              {unmatched.map((pin) => (
                <span key={pin.machine_pin} className="rounded-md bg-white px-2 py-1 font-mono text-xs text-stone-800 ring-1 ring-amber-200">
                  PIN {pin.machine_pin} · {pin.total} tap
                </span>
              ))}
            </div>
          </Alert>
        ) : null}
      </CardBody>
    </Card>
  );
}

function DeviceItem({ device, canEdit }: { device: Device; canEdit: boolean }) {
  const [editing, setEditing] = useState(false);
  const confirm = useConfirm();
  const action = useAdminAction({ followRedirect: false });
  const initial = { name: device.name, serial_number: device.serial_number, is_active: device.is_active };
  const form = useForm(initial);

  const save = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "PUT", path: `/admin/attendance-settings/devices/${device.id}`, body: form.values },
      { onSuccess: () => setEditing(false), onError: (e) => form.setErrors(e.errors) },
    );
  };
  const remove = async () => {
    const ok = await confirm({ title: "Hapus mesin ini?", description: "Mesin yang sudah punya riwayat tap hanya dinonaktifkan.", confirmLabel: "Hapus", danger: true });
    if (ok) action.mutate({ method: "DELETE", path: `/admin/attendance-settings/devices/${device.id}` });
  };

  if (editing) {
    return (
      <li className="p-4">
        <form onSubmit={save} noValidate className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field label="Nama mesin" error={form.error("name")} required>
            <Input value={form.values.name} onChange={(e) => form.set("name", e.target.value)} maxLength={120} />
          </Field>
          <Field label="Nomor seri (SN)" error={form.error("serial_number")} required>
            <Input value={form.values.serial_number} onChange={(e) => form.set("serial_number", e.target.value)} maxLength={60} className="font-mono" />
          </Field>
          <Checkbox className="sm:col-span-2" checked={form.values.is_active} onChange={(e) => form.set("is_active", e.target.checked)} label="Aktif" />
          <div className="flex justify-end gap-2 sm:col-span-2">
            <Button
              type="button"
              variant="secondary"
              onClick={() => {
                form.reset(initial);
                setEditing(false);
              }}
            >
              Batal
            </Button>
            <Button type="submit" loading={action.isPending}>
              Simpan
            </Button>
          </div>
        </form>
      </li>
    );
  }

  return (
    <li className="flex flex-col gap-2 p-4 sm:flex-row sm:items-center sm:justify-between">
      <div className="min-w-0">
        <p className="flex flex-wrap items-center gap-2 text-sm font-medium text-ink">
          {device.name} <DeviceStatus device={device} />
        </p>
        <p className="mt-0.5 font-mono text-xs text-stone-500">{device.serial_number}</p>
      </div>
      <div className="flex items-center gap-4 text-sm">
        <dl className="flex gap-4">
          <div>
            <dt className="text-[11px] text-stone-400">Terakhir terhubung</dt>
            <dd className="text-stone-600">{device.last_seen_at ? formatRelative(device.last_seen_at) : "—"}</dd>
          </div>
          <div className="text-right">
            <dt className="text-[11px] text-stone-400">Tap hari ini</dt>
            <dd className="font-semibold tabular text-ink">{formatNumber(device.today_count)}</dd>
          </div>
        </dl>
        {canEdit ? (
          <div className="ml-auto flex items-center gap-1">
            <Button variant="ghost" size="icon-sm" aria-label={`Ubah mesin ${device.name}`} title="Ubah" onClick={() => setEditing(true)}>
              <Icons.pencil />
            </Button>
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus mesin ${device.name}`} title="Hapus" onClick={remove}>
              <Icons.trash />
            </Button>
          </div>
        ) : null}
      </div>
    </li>
  );
}

function NewDeviceForm() {
  const empty = { name: "", serial_number: "" };
  const form = useForm(empty);
  const action = useAdminAction({ followRedirect: false });
  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "POST", path: "/admin/attendance-settings/devices", body: form.values },
      { onSuccess: () => form.reset(empty), onError: (e) => form.setErrors(e.errors) },
    );
  };
  return (
    <form onSubmit={submit} noValidate className="flex flex-col gap-3 rounded-xl border border-dashed border-stone-300 p-4 sm:flex-row sm:items-start">
      <Field error={form.error("name")} className="flex-1">
        <Input
          aria-label="Nama mesin"
          value={form.values.name}
          onChange={(e) => form.set("name", e.target.value)}
          placeholder="Nama mesin, misalnya Pintu masuk gudang"
          maxLength={120}
        />
      </Field>
      <Field error={form.error("serial_number")} className="sm:w-56">
        <Input
          aria-label="Nomor seri (SN)"
          value={form.values.serial_number}
          onChange={(e) => form.set("serial_number", e.target.value)}
          placeholder="Nomor seri (SN)"
          maxLength={60}
          className="font-mono"
        />
      </Field>
      <Button type="submit" variant="secondary" loading={action.isPending}>
        <Icons.plus /> Tambah Mesin
      </Button>
    </form>
  );
}

/* ----------------------------------------------------------- aturan -- */

function RulesCard({ data, canEdit }: { data: SettingsIndex; canEdit: boolean }) {
  const form = useForm({ require_selfie: data.requireSelfie, allow_outside_radius: data.allowOutside, default_method: data.defaultMethod ?? "both" });
  const action = useAdminAction({ followRedirect: false });
  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate({ method: "PUT", path: "/admin/attendance-settings", body: form.values }, { onError: (e) => form.setErrors(e.errors) });
  };
  return (
    <Card>
      <CardHeader title="Aturan Absen" />
      <CardBody>
        <form onSubmit={submit} noValidate className="space-y-4">
          <Checkbox
            checked={form.values.require_selfie}
            disabled={!canEdit}
            onChange={(e) => form.set("require_selfie", e.target.checked)}
            label="Wajib selfie"
            description="Foto wajah diambil saat menekan Absen di HP, supaya tidak bisa dititipkan."
          />
          <Checkbox
            checked={form.values.allow_outside_radius}
            disabled={!canEdit}
            onChange={(e) => form.set("allow_outside_radius", e.target.checked)}
            label="Izinkan absen di luar radius"
            description="Tetap tercatat, tapi diberi tanda 'Di luar lokasi' untuk dicek admin."
          />
          <Field label="Metode untuk karyawan baru" hint="Bisa diganti per karyawan." error={form.error("default_method")}>
            <Select
              value={form.values.default_method}
              disabled={!canEdit}
              onChange={(e) => form.set("default_method", e.target.value)}
              options={ATTENDANCE_METHODS.map((m) => ({ value: m.value, label: m.label }))}
            />
          </Field>
          {canEdit ? (
            <div className="flex justify-end">
              <Button type="submit" loading={action.isPending}>
                <Icons.check /> Simpan Aturan
              </Button>
            </div>
          ) : null}
        </form>
      </CardBody>
    </Card>
  );
}
