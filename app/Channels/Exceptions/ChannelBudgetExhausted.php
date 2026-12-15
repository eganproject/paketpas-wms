<?php

namespace App\Channels\Exceptions;

/**
 * Jatah panggilan yang Paketpas tetapkan sendiri untuk satu toko habis
 * (bukan marketplace yang menolak). Pekerjaan cukup ditunda sampai jatah
 * menit berikutnya; toko tidak diistirahatkan dan tidak dihitung gagal.
 */
class ChannelBudgetExhausted extends ChannelRateLimited {}
