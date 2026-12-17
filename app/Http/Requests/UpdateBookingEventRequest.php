<?php

namespace App\Http\Requests;

use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use App\Services\ImageProcessingService;
use Illuminate\Validation\Rule;

class UpdateBookingEventRequest extends FormRequest
{

    protected $imageProcessor;
    protected $band;


    public function __construct(ImageProcessingService $imageProcessor)
    {
        $this->imageProcessor = $imageProcessor;
    }
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize()
    {
        $band = $this->route('band');

        return $this->user()->canWrite('events', $band->id);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date' => 'required|date',
            'start_time' => 'nullable|date_format:H:i',
            'end_time' => 'nullable|date_format:H:i',
            'venue_name' => 'nullable|string|max:255',
            'venue_address' => 'nullable|string|max:500',
            'price' => 'nullable|numeric|min:0',
            'title' => 'required|string',
            'notes' => 'nullable|string',
            'roster_id' => 'nullable|exists:rosters,id',
            // additional_data and its sub-keys are 'sometimes' so partial
            // updates (e.g. the per-event price editor on the Payout block)
            // don't need to round-trip the entire event config every save.
            'additional_data' => 'sometimes|array',
            'additional_data.migrated_from_event_id' => 'nullable|integer',
            'additional_data.public' => 'sometimes|required|boolean',
            'additional_data.outside' => 'sometimes|required|boolean',
            'additional_data.lodging' => 'sometimes|required|array',
            'additional_data.production_needed' => 'sometimes|required|boolean',
            'additional_data.backline_provided' => 'sometimes|required|boolean',
            'additional_data.attire' => 'nullable|string',
            'additional_data.times' => 'nullable|array',
            'additional_data.times.*.title' => 'required|string',
            'additional_data.times.*.time' => 'required|date_format:Y-m-d H:i',
            // An item's optional end, as the app's timeline editor stores it.
            // Without a rule validated() drops it, so a web save would wipe it.
            'additional_data.times.*.end' => 'nullable|string|max:20',
            'additional_data.wedding' => 'nullable|array',
            'additional_data.wedding.onsite' => 'required_with:additional_data.wedding|boolean',
            'additional_data.wedding.dances' => 'nullable|array',
            'additional_data.wedding.dances.*.title' => 'required|string',
            'additional_data.wedding.dances.*.data' => 'nullable|string',
            // Without a rule validated() drops it, so an editor save would wipe it.
            'additional_data.wedding.colors' => 'nullable|string',
            'additional_data.wedding.details' => 'nullable|array',
            'additional_data.wedding.details.*.title' => 'required|string',
            'additional_data.wedding.details.*.data' => 'nullable|string',
            'additional_data.performance' => 'nullable|array',
            'additional_data.performance.notes' => 'nullable|string',
            'additional_data.performance.songs' => 'nullable|array',
            'additional_data.performance.songs.*.title' => 'nullable|string',
            'additional_data.performance.songs.*.url' => 'nullable|url',
            'additional_data.performance.charts' => 'nullable|array',
        ];
    }

    /**
     * Prepare the data for validation.
     *
     * @return void
     */
    protected function prepareForValidation()
    {
        $this->formatDateTimes();
        $this->processImages();
    }

    protected function processImages()
    {
        // Process notes field if it contains base64 images
        if ($this->has('notes'))
        {
            $processedNotes = $this->imageProcessor->processContent(
                $this->input('notes'),
                $this->route('band')->site_name . '/event_uploads',
                true
            );
            $this->merge(['notes' => $processedNotes]);
        }

        if ($this->has('additional_data.attire'))
        {
            $processedAttire = $this->imageProcessor->processContent(
                $this->input('additional_data.attire'),
                $this->route('band')->site_name . '/event_uploads',
                true
            );
            $this->merge(['additional_data' => array_merge($this->input('additional_data'), ['attire' => $processedAttire])]);
        }

        // Process performance notes field if it contains base64 images
        if ($this->has('additional_data.performance.notes'))
        {
            $processedperformanceNotes = $this->imageProcessor->processContent(
                $this->input('additional_data.performance.notes'),
                $this->route('band')->site_name . '/event_uploads',
                true
            );
            $currentAdditionalData = $this->input('additional_data');
            $currentAdditionalData['performance']['notes'] = $processedperformanceNotes;
            $this->merge(['additional_data' => $currentAdditionalData]);
        }
    }

    /**
     * Format the datetime fields.
     *
     * @return void
     */
    protected function formatDateTimes()
    {
        if ($this->has('additional_data.times'))
        {
            $formattedTimes = collect($this->input('additional_data.times'))->map(function ($timeEntry)
            {
                if (isset($timeEntry['time']))
                {
                    $timeEntry['time'] = $this->formatDateTime($timeEntry['time']);
                }
                return $timeEntry;
            })->filter()->all();

            $this->merge([
                'additional_data' => array_merge($this->input('additional_data'), ['times' => $formattedTimes])
            ]);
        }
    }

    /**
     * Format a single datetime string.
     *
     * @param string|null $dateTime
     * @return string|null
     */
    protected function formatDateTime($dateTime)
    {
        if (!$dateTime) return null;

        try
        {
            return Carbon::parse($dateTime)->format('Y-m-d H:i');
        }
        catch (\Exception $e)
        {
            return null;
        }
    }
}
