<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Mail\Forwarder;
use App\Models\Mail\MailDomain;
use App\Models\Mail\Mailbox;
use App\Repositories\MailRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Email domains, accounts and forwarders — rows in Postfix's `mailserver` database. */
class MailController extends Controller
{
    public function __construct(private readonly MailRepository $mail)
    {
    }

    // ---- Domains ------------------------------------------------------------

    public function domains(Request $request): JsonResponse
    {
        return response()->json(['domains' => $this->mail->domains($request)]);
    }

    public function refresh(): JsonResponse
    {
        $count = $this->mail->refreshDns();

        return response()->json(['message' => "DNS checked again for {$count} domain(s).", 'redirect_to' => '/mail/domains']);
    }

    public function storeDomain(Request $request): JsonResponse
    {
        $request->merge(['name' => strtolower(trim((string) $request->input('name'), " ./"))]);
        $data = $request->validate([
            'name' => ['required', 'max:50', SiteController::DOMAIN, Rule::unique('mail.virtual_domains', 'name')],
            'dkim' => 'nullable|boolean',
            'apply_dns' => 'nullable|boolean',
        ]);
        $result = $this->mail->storeDomain($data);

        return response()->json([
            'message' => implode(' ', $result['report']),
            'id' => $result['domain']->id,
            'redirect_to' => "/mail/domains/{$result['domain']->id}/show",
        ]);
    }

    public function destroyDomain(MailDomain $domain): JsonResponse
    {
        $this->mail->destroyDomain($domain);

        return response()->json(['message' => "{$domain->name} no longer receives mail on this server."]);
    }

    public function dkim(Request $request, MailDomain $domain): JsonResponse
    {
        $message = $this->mail->generateDkim($domain, $request->boolean('rotate'));

        return response()->json(['message' => $message], str_starts_with($message, 'DKIM:') ? 422 : 200);
    }

    public function dns(MailDomain $domain): JsonResponse
    {
        $message = $this->mail->applyDns($domain);

        return response()->json(['message' => $message], str_starts_with($message, 'DNS records were not') ? 422 : 200);
    }

    /** Install Roundcube (if needed) and add the mail.<domain> webmail sites, in the background. */
    public function webmail(Request $request): JsonResponse
    {
        $webmail = app(\App\Services\Webmail::class);
        $install = ! $webmail->status(true)['installed'];
        try {
            $webmail->start($install, $request->user()?->id);
        } catch (\App\Services\HelperException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => ($install ? 'Installing Roundcube, then adding' : 'Adding')
            . ' a webmail site for every mail.<domain> in the background — this page shows the progress.', 'redirect_to' => '/mail/domains']);
    }

    public function mailHost(MailDomain $domain): JsonResponse
    {
        $message = $this->mail->secureMailHost($domain);

        return response()->json(['message' => $message], str_contains($message, 'has no certificate') ? 422 : 200);
    }

    /** Opened in a modal from the domain page (§6.4 action forms). */
    public function mailboxForm(MailDomain $domain): JsonResponse
    {
        return response()->json(['data' => $this->mail->mailboxForm(null, $domain->id, "/mail/domains/{$domain->id}/show")]);
    }

    public function forwarderForm(MailDomain $domain): JsonResponse
    {
        return response()->json(['data' => $this->mail->forwarderForm(null, $domain->id, "/mail/domains/{$domain->id}/show")]);
    }

    // ---- Accounts -----------------------------------------------------------

    public function mailboxes(Request $request): JsonResponse
    {
        return response()->json(['mailboxes' => $this->mail->mailboxes($request)]);
    }

    public function storeMailbox(Request $request): JsonResponse
    {
        $request->merge(['local' => strtolower(trim((string) $request->input('local')))]);
        $data = $request->validate([
            'local' => ['required', 'max:64', 'regex:/^[a-z0-9][a-z0-9._%+-]*$/'],
            'domain_id' => ['required', Rule::exists('mail.virtual_domains', 'id')],
            'password' => 'required|string|min:10|max:200|confirmed',
        ]);
        $domain = MailDomain::findOrFail($data['domain_id']);
        $email = "{$data['local']}@{$domain->name}";
        if (Mailbox::where('email', $email)->exists() || Forwarder::where('source', $email)->exists()) {
            return response()->json(['message' => "{$email} already exists.", 'errors' => ['local' => ["{$email} already exists."]]], 422);
        }

        $mailbox = $this->mail->storeMailbox($domain, $data['local'], $data['password']);

        return response()->json(['message' => "{$mailbox->email} created.", 'id' => $mailbox->id]);
    }

    public function updateMailbox(Request $request, Mailbox $mailbox): JsonResponse
    {
        $data = $request->validate(['password' => 'required|string|min:10|max:200|confirmed']);
        $this->mail->updateMailboxPassword($mailbox, $data['password']);

        return response()->json(['message' => "Password changed for {$mailbox->email}.", 'id' => $mailbox->id]);
    }

    public function destroyMailbox(Mailbox $mailbox): JsonResponse
    {
        $this->mail->destroyMailbox($mailbox);

        return response()->json(['message' => "{$mailbox->email} and its mail were deleted."]);
    }

    // ---- Forwarders ---------------------------------------------------------

    public function forwarders(Request $request): JsonResponse
    {
        return response()->json(['forwarders' => $this->mail->forwarders($request)]);
    }

    private function forwarderData(Request $request): array
    {
        $request->merge([
            'local' => strtolower(trim((string) $request->input('local'))),
            'destinations' => array_values(array_filter(array_map('trim', (array) $request->input('destinations', [])))),
        ]);

        return $request->validate([
            'local' => ['required', 'max:64', 'regex:/^(\*|[a-z0-9][a-z0-9._%+-]*)$/'],
            'domain_id' => ['required', Rule::exists('mail.virtual_domains', 'id')],
            'destinations' => 'required|array|min:1|max:20',
            'destinations.*' => 'email',
        ]);
    }

    public function storeForwarder(Request $request): JsonResponse
    {
        $data = $this->forwarderData($request);
        $forwarder = $this->mail->saveForwarder(null, MailDomain::findOrFail($data['domain_id']), $data['local'], $data['destinations']);

        return response()->json(['message' => "Mail to {$forwarder->source} is now forwarded.", 'id' => $forwarder->id]);
    }

    public function updateForwarder(Request $request, Forwarder $forwarder): JsonResponse
    {
        $data = $this->forwarderData($request);
        $forwarder = $this->mail->saveForwarder($forwarder, MailDomain::findOrFail($data['domain_id']), $data['local'], $data['destinations']);

        return response()->json(['message' => 'Forwarder saved.', 'id' => $forwarder->id]);
    }

    public function destroyForwarder(Forwarder $forwarder): JsonResponse
    {
        $this->mail->destroyForwarder($forwarder);

        return response()->json(['message' => 'Forwarder deleted.']);
    }
}
