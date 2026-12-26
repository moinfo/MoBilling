<?php

namespace App\Http\Controllers;

use App\Models\WhatsappContact;
use App\Models\WhatsappFollowup;
use Illuminate\Http\Request;

class WhatsappFollowupController extends Controller
{
    /** Same ownership rule as WhatsappContactController: admins (view_all), the owner, or a shared/unowned contact. */
    private function authorizeAccess(WhatsappContact $contact): void
    {
        $user = auth()->user();
        if (!$user->hasPermission('whatsapp_contacts.view_all')
            && !is_null($contact->created_by)
            && $contact->created_by !== $user->id) {
            abort(403, 'You can only manage contacts you registered.');
        }
    }

    public function index(WhatsappContact $whatsappContact)
    {
        $this->authorizeAccess($whatsappContact);

        return response()->json(
            $whatsappContact->followups()->with('user:id,name')->get()
        );
    }

    public function store(Request $request, WhatsappContact $whatsappContact)
    {
        $this->authorizeAccess($whatsappContact);

        $data = $request->validate([
            'call_date'          => 'required|date',
            'outcome'            => 'required|in:answered,no_answer,callback,interested,not_interested,converted',
            'notes'              => 'nullable|string',
            'next_followup_date' => 'nullable|date',
        ]);

        $data['whatsapp_contact_id'] = $whatsappContact->id;
        $data['user_id'] = auth()->id();

        $followup = WhatsappFollowup::create($data);

        // Update contact's next follow-up date if provided
        if (!empty($data['next_followup_date'])) {
            $whatsappContact->update(['next_followup_date' => $data['next_followup_date']]);
        }

        // A real call just happened -- close out the oldest pending cadence call-touch,
        // so the automated scheduler doesn't keep nagging about a call already made.
        $whatsappContact->followupTouches()
            ->where('channel', 'call')
            ->where('status', 'pending')
            ->oldest('scheduled_for')
            ->first()
            ?->update(['status' => 'done', 'completed_at' => now(), 'completed_by' => auth()->id()]);

        return response()->json($followup->load('user:id,name'), 201);
    }

    public function destroy(WhatsappContact $whatsappContact, WhatsappFollowup $followup)
    {
        $this->authorizeAccess($whatsappContact);

        if ($followup->whatsapp_contact_id !== $whatsappContact->id) {
            abort(404);
        }

        $followup->delete();
        return response()->json(null, 204);
    }

    /** Calls (or, with ?channel=whatsapp, WhatsApp sends) due today or overdue, right now. */
    public function callQueue(Request $request)
    {
        $channel = $request->query('channel', 'call') === 'whatsapp' ? 'whatsapp' : 'call';

        $touches = \App\Models\WhatsappFollowupTouch::where('channel', $channel)
            ->where('status', 'pending')
            ->where('scheduled_for', '<=', now()->toDateString())
            ->with('contact:id,name,phone,label')
            ->orderBy('scheduled_for')
            ->get();

        return response()->json(
            $touches->filter(fn ($t) => $t->contact)->map(fn ($t) => [
                'touch_id'      => $t->id,
                'contact_id'    => $t->contact->id,
                'name'          => $t->contact->name,
                'phone'         => $t->contact->phone,
                'label'         => $t->contact->label,
                'day_mark'      => $t->day_mark,
                'scheduled_for' => $t->scheduled_for->toDateString(),
                // scheduled_for is always <= today here, so this is always >= 0 (0 = due today).
                'days_overdue'  => (int) now()->startOfDay()->diffInDays($t->scheduled_for),
            ])->values()
        );
    }

    /** Every pending cadence touch (call + WhatsApp) across all leads, for the Calendar tab. */
    public function calendar()
    {
        $touches = \App\Models\WhatsappFollowupTouch::where('status', 'pending')
            ->with('contact:id,name,phone')
            ->orderBy('scheduled_for')
            ->get(['id', 'whatsapp_contact_id', 'channel', 'day_mark', 'scheduled_for']);

        return response()->json(
            $touches->filter(fn ($t) => $t->contact)->map(fn ($t) => [
                'date'       => $t->scheduled_for->toDateString(),
                'channel'    => $t->channel,
                'day_mark'   => $t->day_mark,
                'contact_id' => $t->contact->id,
                'name'       => $t->contact->name,
                'phone'      => $t->contact->phone,
            ])->values()
        );
    }
}
