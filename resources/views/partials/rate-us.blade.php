{{-- Star rating card for guests. Happy guests (4-5) get the restaurant's Google review link afterwards. --}}
<style>.rate-star { color: color-mix(in srgb, var(--menu-muted, #64748b) 40%, transparent); }</style>
<section class="card mt-6 text-center" data-rate>
    <h2 class="section-title">{{ __('How was your experience?') }}</h2>
    <div class="my-3 flex justify-center gap-1" dir="ltr" data-stars>
        @for ($i = 1; $i <= 5; $i++)
            <button type="button" class="rate-star text-4xl transition" data-star="{{ $i }}" aria-label="{{ $i }}">★</button>
        @endfor
    </div>
    <div class="hidden space-y-3" data-rate-more>
        <textarea class="field min-h-20 py-2" maxlength="1000" data-comment placeholder="{{ __('Tell us more (optional)') }}"></textarea>
        <button type="button" class="btn-primary w-full" data-send-rate>{{ __('Send') }}</button>
        <p class="hidden text-sm font-semibold text-red-700" role="alert" data-rate-error>{{ __('Your rating was not sent. Please try again in a moment.') }}</p>
    </div>
    <div class="hidden space-y-3" data-rate-done>
        <p class="font-semibold text-emerald-700">{{ __('Thank you for your feedback!') }}</p>
        <a href="#" target="_blank" rel="noopener" class="btn-ghost hidden w-full" data-google>⭐ {{ __('Rate us on Google too') }}</a>
    </div>
</section>
<script>
    (() => {
        const box = document.currentScript.previousElementSibling;
        let rating = 0;
        box.querySelectorAll('[data-star]').forEach((b) => b.addEventListener('click', () => {
            rating = Number(b.dataset.star);
            box.querySelectorAll('[data-star]').forEach((s) => s.style.color = Number(s.dataset.star) <= rating ? '#f59e0b' : '');
            box.querySelector('[data-rate-more]').classList.remove('hidden');
        }));
        box.querySelector('[data-send-rate]').addEventListener('click', async (e) => {
            const button = e.currentTarget;
            const error = box.querySelector('[data-rate-error]');
            button.disabled = true;
            error.classList.add('hidden');
            // a rating the server did not take (no network, too many requests) is said, never thanked for
            const res = await fetch(@js(route('menu.feedback')), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                body: JSON.stringify({ rating, comment: box.querySelector('[data-comment]').value, order: @js($orderToken ?? null) }),
            }).catch(() => null);
            const data = res ? await res.json().catch(() => ({})) : {};
            if (!res || (!res.ok && !data.already)) {
                button.disabled = false;
                error.classList.remove('hidden');
                return;
            }
            box.querySelector('[data-stars]').classList.add('hidden');
            box.querySelector('[data-rate-more]').classList.add('hidden');
            box.querySelector('[data-rate-done]').classList.remove('hidden');
            if (data.google) {
                const a = box.querySelector('[data-google]');
                a.href = data.google;
                a.classList.remove('hidden');
            }
        });
    })();
</script>
