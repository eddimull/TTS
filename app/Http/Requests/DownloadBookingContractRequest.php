<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesContractRecipients;
use App\Models\Contacts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;

/**
 * Web and mobile "download contract" requests. `signer_ids` is optional: when
 * given, the generated PDF carries one signature block per chosen contact (in
 * the order given), the same as the contract that would be sent to them.
 */
class DownloadBookingContractRequest extends FormRequest
{
    use ResolvesContractRecipients;

    public function authorize(): bool
    {
        return true; // Booking access is enforced by route middleware.
    }

    public function rules(): array
    {
        return [
            'signer_ids'   => ['sometimes', 'array'],
            'signer_ids.*' => ['integer', 'distinct', $this->bookingContactRule()],
        ];
    }

    public function messages(): array
    {
        return [
            'signer_ids.*.distinct' => 'Each signer can only be selected once.',
            'signer_ids.*.in'       => 'Signer contact not found on this booking.',
        ];
    }

    public function hasSigners(): bool
    {
        return !empty($this->validated('signer_ids'));
    }

    /**
     * @return Collection<int, Contacts>
     */
    public function signerContacts(): Collection
    {
        return $this->bookingContactsInOrder($this->validated('signer_ids') ?? []);
    }
}
