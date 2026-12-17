"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { BackLink } from "@/components/products/back-link";
import type { ProductGroupData } from "@/components/products/group";
import type { VariationOptions } from "@/components/products/variation-editor";
import { ProductSheet } from "@/components/reports/report-kit";
import { ProductThumb, Sku, StockStatusBadge, type ProductRow } from "@/components/domain/product";
import { Can } from "@/components/session";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Field } from "@/components/ui/field";
import { Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Tooltip } from "@/components/ui/tooltip";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import type { ValidationErrors } from "@/lib/types";

interface Variant {
  id: number;
  sku: string;
  name: string;
  location: string | null;
  stock: number;
  is_active: boolean;
  variant_label: string;
  image_url: string | null;
  stock_status: ProductRow["stock_status"];
}

interface GroupShowData {
  group: ProductGroupData & { variants: Variant[] };
  committed: Record<string, number> | number[];
  options?: VariationOptions;
  candidates: Array<{ id: number; sku: string; name: string }>;
}

const first = (errors: ValidationErrors, key: string) => errors[key]?.[0];

export default function ProductGroupShowPage() {
  const { id, open, update } = useQueryState();
  const { data, error, refetch } = useAdminPage<GroupShowData>(id ? `/admin/products/variants/${id}` : null);
  const confirm = useConfirm();
  const remove = useAdminAction();
  const detach = useAdminAction({ followRedirect: false });

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (!data) return <PageSkeleton />;

  const { group } = data;
  const committed = (variantId: number) => Number((data.committed as Record<string, number>)[variantId] ?? 0);
  const totalStock = group.variants.reduce((sum, variant) => sum + Number(variant.stock || 0), 0);
  const attributes = [group.option1_name, group.option2_name].filter(Boolean).join(" × ");

  const destroy = async () => {
    const ok = await confirm({
      title: "Hapus produk induk ini?",
      description: "Hanya induknya yang dihapus. Semua varian tetap ada sebagai barang biasa beserta stok dan riwayatnya.",
      confirmLabel: "Hapus",
      danger: true,
    });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/products/variants/${group.id}` });
  };

  const release = async (variant: Variant) => {
    const ok = await confirm({
      title: `Lepas ${variant.sku} dari produk ini?`,
      description: "Barangnya tetap ada sebagai barang tanpa varian.",
      confirmLabel: "Lepas",
      danger: true,
    });
    if (ok) detach.mutate({ method: "DELETE", path: `/admin/products/variants/${group.id}/variants/${variant.id}` });
  };

  const columns: Column<Variant>[] = [
    {
      key: "variant",
      header: "Varian",
      primary: true,
      cell: (variant) => (
        <div className="flex items-center gap-3">
          <ProductThumb url={variant.image_url ?? group.image_url} name={variant.name} />
          <div className="min-w-0">
            <p className="whitespace-nowrap text-sm font-medium text-ink">{variant.variant_label || "—"}</p>
            {!variant.is_active ? <Badge tone="neutral">Nonaktif</Badge> : null}
          </div>
        </div>
      ),
    },
    { key: "sku", header: "SKU", cell: (variant) => <Sku value={variant.sku} /> },
    { key: "location", header: "Lokasi", hideOnMobile: true, cell: (variant) => <span className="font-mono text-xs text-stone-500">{variant.location || "—"}</span> },
    { key: "stock", header: "Stok", align: "right", cell: (variant) => <span className="font-semibold text-ink tabular-nums">{formatNumber(variant.stock)}</span> },
    {
      key: "committed",
      header: (
        <Tooltip content="Unit yang sudah tercantum di dokumen barang keluar yang belum diproses.">
          <span className="inline-flex items-center gap-1">
            Dijanjikan <Icons.info className="size-3.5" aria-hidden="true" />
          </span>
        </Tooltip>
      ),
      mobileLabel: "Dijanjikan",
      align: "right",
      cell: (variant) => <span className="text-stone-600 tabular-nums">{formatNumber(committed(variant.id))}</span>,
    },
    { key: "status", header: "Status", cell: (variant) => <StockStatusBadge status={variant.stock_status} /> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (variant) => (
        <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()}>
          <Button asChild variant="ghost" size="icon" title="Kartu stok">
            <Link href={`/products/detail?id=${variant.id}`} aria-label={`Kartu stok ${variant.sku}`}>
              <Icons.clipboard />
            </Link>
          </Button>
          <Can ability="products.update">
            <Button asChild variant="ghost" size="icon" title="Ubah varian">
              <Link href={`/products/detail/edit?id=${variant.id}`} aria-label={`Ubah varian ${variant.sku}`}>
                <Icons.pencil />
              </Link>
            </Button>
            <Button type="button" variant="ghost" size="icon" title="Lepas dari produk" aria-label={`Lepas ${variant.sku} dari produk`} className="hover:text-red-600" onClick={() => release(variant)}>
              <Icons.close />
            </Button>
          </Can>
        </div>
      ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/products">Barang</BackLink>}
        title={group.name}
        summary={[group.category, `${group.variants.length} varian`].filter(Boolean).join(" · ")}
        actions={
          <>
            <Can ability="products.delete">
              <Button type="button" variant="danger-outline" onClick={destroy} loading={remove.isPending}>
                <Icons.trash /> Hapus
              </Button>
            </Can>
            <Button asChild variant="secondary">
              <Link href={`/products/labels?group=${group.id}`}>
                <Icons.qr /> Cetak QR Varian
              </Link>
            </Button>
            <Can ability="products.update">
              <Button asChild variant="primary">
                <Link href={`/products/variants/detail/edit?id=${group.id}`}>
                  <Icons.pencil /> Ubah Produk & Variasi
                </Link>
              </Button>
            </Can>
          </>
        }
      />

      <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
        <div className="space-y-5">
          <Card className="overflow-hidden">
            {group.image_url ? (
              <img src={group.image_url} alt={group.name} className="aspect-square w-full object-cover" />
            ) : (
              <div className="flex aspect-square w-full items-center justify-center bg-stone-50 text-stone-300">
                <Icons.layers className="size-10" aria-hidden="true" />
              </div>
            )}
            <div className="space-y-2 p-4 text-sm">
              <p className="text-xs text-stone-500">Total stok semua varian</p>
              <p className="text-3xl font-semibold text-ink">
                {formatNumber(totalStock)} <span className="text-base font-normal text-stone-500">{group.unit}</span>
              </p>
              <p className="text-xs text-stone-500">Variasi: {attributes}</p>
              {data.options ? (
                <dl className="space-y-1.5 pt-1 text-xs">
                  {[
                    { name: group.option1_name, values: data.options.option1.map((o) => o.value) },
                    ...(group.option2_name ? [{ name: group.option2_name, values: data.options.option2.map((o) => o.value) }] : []),
                  ].map((tier) => (
                    <div key={tier.name}>
                      <dt className="text-stone-500">{tier.name}</dt>
                      <dd className="mt-1 flex flex-wrap gap-1">
                        {tier.values.map((value) => (
                          <Badge key={value} tone="neutral">
                            {value}
                          </Badge>
                        ))}
                      </dd>
                    </div>
                  ))}
                </dl>
              ) : null}
              {group.description ? <p className="whitespace-pre-line pt-2 text-stone-600">{group.description}</p> : null}
            </div>
          </Card>
          <Can ability="products.update">
            <AttachForm group={group} candidates={data.candidates} />
          </Can>
        </div>

        <div className="space-y-5 lg:col-span-2">
          <Card className="overflow-hidden">
            <CardHeader
              title="Varian"
              description="Stok, lokasi, dan kartu stok tetap per SKU varian. Tambah atau ubah opsi variasi lewat Ubah Produk & Variasi."
            />
            <DataTable
              rows={group.variants}
              columns={columns}
              rowKey={(variant) => variant.id}
              onRowClick={(variant) => update({ buka: variant.id }, { resetPage: false })}
              activeKey={open ? Number(open) : null}
              caption={`Varian ${group.name}`}
              empty={<p className="py-6 text-center text-sm text-stone-500">Belum ada varian.</p>}
            />
          </Card>
        </div>
      </div>

      <ProductSheet id={open} onClose={() => update({ buka: null }, { resetPage: false })} />
    </div>
  );
}

function AttachForm({ group, candidates }: { group: ProductGroupData; candidates: GroupShowData["candidates"] }) {
  const [values, setValues] = useState({ product_id: "", option1: "", option2: "" });
  const [errors, setErrors] = useState<ValidationErrors>({});
  const action = useAdminAction({ followRedirect: false });

  const submit = (event: FormEvent) => {
    event.preventDefault();
    setErrors({});
    action.mutate(
      {
        method: "POST",
        path: `/admin/products/variants/${group.id}/attach`,
        body: { product_id: values.product_id, option1: values.option1, ...(group.has_second_option ? { option2: values.option2 } : {}) },
      },
      {
        onSuccess: () => setValues({ product_id: "", option1: "", option2: "" }),
        onError: (e) => setErrors(e.isValidation ? e.errors : {}),
      },
    );
  };

  return (
    <Card>
      <CardHeader title="Gabungkan Barang yang Ada" description="Jadikan barang yang sudah terdaftar sebagai varian. SKU, stok, dan riwayatnya tidak berubah." />
      <CardBody>
        <form onSubmit={submit} className="space-y-3" noValidate>
          <Field label="Barang" error={first(errors, "product_id")} required>
            <Select
              value={values.product_id}
              onChange={(e) => setValues((v) => ({ ...v, product_id: e.target.value }))}
              placeholder="Pilih barang tanpa varian…"
              options={candidates.map((candidate) => ({ value: String(candidate.id), label: `${candidate.sku} — ${candidate.name}` }))}
            />
          </Field>
          <div className="grid grid-cols-2 gap-3">
            <Field label={group.option1_name} error={first(errors, "option1")} required>
              <Input value={values.option1} onChange={(e) => setValues((v) => ({ ...v, option1: e.target.value }))} />
            </Field>
            {group.has_second_option ? (
              <Field label={group.option2_name} error={first(errors, "option2")} required>
                <Input value={values.option2} onChange={(e) => setValues((v) => ({ ...v, option2: e.target.value }))} />
              </Field>
            ) : null}
          </div>
          <Button type="submit" variant="secondary" className="w-full" loading={action.isPending}>
            <Icons.plus /> Jadikan Varian
          </Button>
        </form>
      </CardBody>
    </Card>
  );
}
