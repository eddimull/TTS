<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesContractRecipients;
use App\Models\Contacts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;

/**
 * Amend a signed booking contract (web and mobile). Route middleware checks
 * band membership; sending an amendment also needs booking write access.
 */
class StoreContractAmendmentRequest extends FormRequest
{
    use ResolvesContractRecipients;

    public function authorize(): bool
    {
        $booking = $this->routeBooking();

        return $booking !== null
            && (bool) $this->user()?->canWrite('bookings', $booking->band_id);
    }

    public function rules(): array
    {
        return [
            'price'               => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'events'              => ['nullable', 'array'],
            'events.*.id'         => ['required', 'integer', 'distinct'],
            'events.*.start_time' => ['nullable', 'date_format:H:i'],
            'events.*.end_time'   => ['nullable', 'date_format:H:i'],
            'note'                => ['nullable', 'string', 'max:5000'],
            'signer_ids'          => ['required', 'array', 'min:1'],
            'signer_ids.*'        => ['required', 'integer', 'distinct', $this->bookingContactRule()],
            'cc_ids'              => ['nullable', 'array'],
            'cc_ids.*'            => ['integer', 'distinct', $this->bookingContactRule()],
        ];
    }

    public function messages(): array
    {
        return [
            'signer_ids.required'   => 'At least one signer is required.',
            'signer_ids.min'        => 'At least one signer is required.',
            'signer_ids.*.distinct' => 'Each signer can only be selected once.',
            'signer_ids.*.in'       => 'Signer contact not found on this booking.',
            'cc_ids.*.in'           => 'CC contact not found on this booking.',
        ];
    }

    /**
     * @return array{price?: mixed, events?: array, note?: ?string}
     */
    public function amendmentData(): array
    {
        return collect($this->validated())->only(['price', 'events', 'note'])->all();
    }

    /**
     * @return Collection<int, Contacts>
     */
    public function signerContacts(): Collection
    {
        return $this->bookingContactsInOrder($this->validated('signer_ids', []));
    }

    /**
     * @return Collection<int, Contacts>
     */
    public function ccContacts(): Collection
    {
        $signerIds = $this->signerContacts()->pluck('id')->all();

        return $this->bookingContactsInOrder($this->validated('cc_ids') ?? [])
            ->reject(fn (Contacts $contact) => in_array($contact->id, $signerIds, true))
            ->values();
    }
}
