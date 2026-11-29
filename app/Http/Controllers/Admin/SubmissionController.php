<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\SubmissionValue;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SubmissionController extends Controller
{
    public function index($formId)
    {
        $form = Form::ownedBy(Auth::id())->with('fields')->findOrFail($formId);
        $submissions = $form->submissions()->with('values')->paginate(10);
        $submissionsCount = $form->submissions()->count();

        return view('admin.submissions.index', compact('form', 'submissions', 'submissionsCount'));
    }

    public function export($formId)
    {
        $form = Form::ownedBy(Auth::id())->with('fields')->findOrFail($formId);

        $filename = Str::slug($form->title) ?: 'form-'.$form->id;

        return response()->streamDownload(function () use ($form) {
            $stream = fopen('php://output', 'w');

            // BOM لتجنب مشاكل الترميز العربي في Excel
            fwrite($stream, "\xEF\xBB\xBF");

            $headers = ['Submission ID', 'IP Address', 'User Agent', 'Submitted At'];
            foreach ($form->fields as $field) {
                $headers[] = $field->label;
            }
            fputcsv($stream, array_map([$this, 'csvSafe'], $headers));

            // معالجة على دفعات حتى لا تُحمَّل كل الردود في الذاكرة
            $form->submissions()->with('values')->chunkById(500, function ($submissions) use ($form, $stream) {
                foreach ($submissions as $submission) {
                    $row = [
                        $submission->id,
                        $submission->ip_address,
                        $submission->user_agent,
                        $submission->created_at->format('Y-m-d H:i:s'),
                    ];

                    $values = $submission->values->keyBy('field_id');

                    foreach ($form->fields as $field) {
                        $value = $values->get($field->id);

                        if (! $value) {
                            $row[] = '';
                        } elseif ($field->field_type === 'file') {
                            $row[] = route('forms.submissions.file', $value->id);
                        } else {
                            $row[] = $value->value;
                        }
                    }

                    fputcsv($stream, array_map([$this, 'csvSafe'], $row));
                }
            });

            fclose($stream);
        }, $filename.'_responses.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function viewFile(SubmissionValue $submissionValue)
    {
        $submissionValue->loadMissing('field.form', 'submission');
        $field = $submissionValue->field;

        // الملف يجب أن يتبع نموذجاً يملكه الأدمن الحالي
        if (! $field || $field->field_type !== 'file' || (int) $field->form?->created_by !== (int) Auth::id()) {
            abort(404);
        }

        $path = $submissionValue->value;
        $disk = Storage::disk('s3');

        if (! $disk->exists($path)) {
            abort(404, 'الملف غير موجود.');
        }

        // التنزيل كمرفق (وليس عرضاً داخل الموقع) يمنع تنفيذ ملفات HTML/SVG الخبيثة
        return $disk->download($path, basename($path), [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /**
     * منع حقن المعادلات في Excel (CSV Injection)
     */
    private function csvSafe($value): string
    {
        $value = (string) $value;

        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
