<?php

namespace Tests\Support;

use App\Support\Frontend\ViewDataSerializer;
use App\View\PageViewFinder;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Illuminate\View\View;

/**
 * Halaman admin kini dirender oleh Next.js, jadi HTML dari Laravel hanya
 * halaman pengalih. Supaya tes lama yang memeriksa isi halaman
 * (assertSee, assertDontSee, ...) tetap berarti, "isi" halaman admin di tes
 * adalah semua nilai yang dikirim ke tampilan (data view hasil
 * ViewDataSerializer, sama dengan yang diterima Next) ditambah pesan flash
 * dan galat validasi.
 */
class PageTestResponse extends TestResponse
{
    private ?string $pageText = null;

    public function getContent(): string|false
    {
        $original = $this->baseResponse->getOriginalContent();

        if (! $original instanceof View || ! PageViewFinder::isPage($original->name())) {
            return parent::getContent();
        }

        return $this->pageText ??= $this->pageText($original);
    }

    private function pageText(View $view): string
    {
        $data = (new ViewDataSerializer(auth()->user(), request()->route()?->getName()))
            ->viewData(collect($view->getData())->except(['__env', 'app', 'errors'])->all());

        $leaves = [];
        array_walk_recursive($data, function ($value) use (&$leaves) {
            if (is_scalar($value) && ! is_bool($value)) {
                $leaves[] = (string) $value;
            }
        });

        if (app()->bound('session.store')) {
            $session = app('session.store');

            foreach (array_merge((array) $session->get('_flash.old', []), (array) $session->get('_flash.new', [])) as $key) {
                $value = $session->get($key);
                array_walk_recursive($value, function ($item) use (&$leaves) {
                    is_scalar($item) && $leaves[] = (string) $item;
                });
                is_scalar($value) && $leaves[] = (string) $value;
            }

            $errors = $session->get('errors');
            $bag = $errors instanceof ViewErrorBag ? $errors->getBag('default') : $errors;

            if ($bag instanceof MessageBag) {
                array_push($leaves, ...$bag->all());
            }
        }

        return implode("\n", $leaves)."\n".implode("\n", array_map(e(...), $leaves));
    }
}
