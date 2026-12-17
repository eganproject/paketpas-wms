/** Produk induk (ProductGroup) seperti dikirim ProductGroupController. */
export interface ProductGroupData {
  id: number;
  name: string;
  category: string | null;
  unit: string;
  description: string | null;
  option1_name: string;
  option2_name: string | null;
  is_active: boolean;
  image_url: string | null;
  has_second_option: boolean;
  /** Foto per opsi variasi pertama, mis. { Merah: "https://..." }. */
  option_images?: Record<string, string>;
}
