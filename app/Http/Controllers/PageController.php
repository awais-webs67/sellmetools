<?php

namespace App\Http\Controllers;

use App\Services\EmailNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class PageController extends Controller
{
    public function __invoke(Request $request, string $page): View
    {
        $viewData = [];

        if ($page === 'contact') {
            $a = random_int(2, 9);
            $b = random_int(1, 8);
            $request->session()->put('contact_math_a', $a);
            $request->session()->put('contact_math_b', $b);
            $request->session()->put('contact_math_answer', $a + $b);

            $viewData = [
                'mathA' => $a,
                'mathB' => $b,
                'contactTsToken' => self::signTimestamp(now()->timestamp),
            ];
        }

        return view("pages.{$page}", $viewData);
    }

    public static function signTimestamp(int $ts): string
    {
        $sig = hash_hmac('sha256', 'smt-contact-ts:'.$ts, (string) config('app.key'));

        return $ts.'.'.$sig;
    }

    public function submitContact(Request $request, EmailNotifier $mailer): RedirectResponse
    {
        // Layer 1: Hidden honeypot trap — real humans never fill these fields
        if (filled($request->input('website')) || filled($request->input('company_url'))) {
            Log::info('Contact spam blocked (honeypot)', ['ip' => $request->ip()]);

            return $this->silentSpamResponse((string) $request->input('email', ''));
        }

        // Layer 2: Signed minimum human fill-time check (>= 3s, <= 2h)
        if (! $this->hasValidFormTimestamp((string) $request->input('_contact_ts', ''))) {
            Log::info('Contact spam blocked (invalid or too-fast form timestamp)', ['ip' => $request->ip()]);

            return $this->silentSpamResponse((string) $request->input('email', ''));
        }

        // Layer 3: Session-bound human math check
        $expectedAnswer = $request->session()->get('contact_math_answer');

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:35'],
            'order_number' => ['nullable', 'string', 'max:40'],
            'subject' => ['required', 'string', 'max:140'],
            'message' => ['required', 'string', 'min:10', 'max:2500'],
            'security_answer' => ['required', 'integer', function (string $attribute, mixed $value, \Closure $fail) use ($expectedAnswer): void {
                if ($expectedAnswer === null || (int) $value !== (int) $expectedAnswer) {
                    $fail('Incorrect security answer. Please solve the quick math question.');
                }
            }],
        ]);

        // Layer 4: Gibberish / random-string bot payload filter (blocks e.g. "gsmvmzzovx" / "qxrnghzlwtytzjzyvvivxvyrnhuyxk")
        if ($this->looksLikeSpamPayload($data)) {
            Log::info('Contact spam blocked (gibberish/bot heuristic)', [
                'ip' => $request->ip(),
                'name' => $data['name'],
                'email' => $data['email'],
            ]);

            return $this->silentSpamResponse($data['email']);
        }

        $request->session()->forget(['contact_math_a', 'contact_math_b', 'contact_math_answer']);

        unset($data['security_answer']);

        $mailer->sendContactMessage($data);

        return redirect()
            ->route('pages.show', 'contact')
            ->with('contact_sent', 'Thank you! Your message has been sent to our support desk. We will reply to '.$data['email'].' shortly.');
    }

    private function hasValidFormTimestamp(string $token): bool
    {
        if (! str_contains($token, '.')) {
            return false;
        }

        [$rawTs, $sig] = explode('.', $token, 2);
        if (! ctype_digit($rawTs) || $sig === '') {
            return false;
        }

        $ts = (int) $rawTs;
        $expectedSig = hash_hmac('sha256', 'smt-contact-ts:'.$ts, (string) config('app.key'));
        if (! hash_equals($expectedSig, $sig)) {
            return false;
        }

        $age = now()->timestamp - $ts;

        return $age >= 3 && $age <= 7200;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function looksLikeSpamPayload(array $data): bool
    {
        $name = trim((string) ($data['name'] ?? ''));
        $message = trim((string) ($data['message'] ?? ''));
        $orderNumber = trim((string) ($data['order_number'] ?? ''));

        // Random spaceless gibberish message (e.g. "qxrnghzlwtytzjzyvvivxvyrnhuyxk")
        if (mb_strlen($message) >= 15 && ! preg_match('/\s/u', $message)) {
            return true;
        }

        // Extreme consonant clusters typical of random bot strings (7+ consonants in a row)
        if (preg_match('/[bcdfghjklmnpqrstvwxz]{7,}/i', $message)) {
            return true;
        }

        // Single-word random gibberish name (e.g. "gsmvmzzovx")
        if (! preg_match('/\s/u', $name) && (mb_strlen($name) >= 20 || preg_match('/[bcdfghjklmnpqrstvwxz]{6,}/i', $name))) {
            return true;
        }

        // Order number filled with pure letters & no digits (real IDs like SMT-100200 contain digits)
        if ($orderNumber !== '' && mb_strlen($orderNumber) >= 6 && preg_match('/^[a-z]+$/i', $orderNumber)) {
            return true;
        }

        // Link spam in contact message (2+ URLs)
        if (preg_match_all('/https?:\/\/\S+/i', $message) >= 2) {
            return true;
        }

        return false;
    }

    private function silentSpamResponse(string $email): RedirectResponse
    {
        $safeEmail = filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : 'your email';

        return redirect()
            ->route('pages.show', 'contact')
            ->with('contact_sent', 'Thank you! Your message has been sent to our support desk. We will reply to '.$safeEmail.' shortly.');
    }
}
