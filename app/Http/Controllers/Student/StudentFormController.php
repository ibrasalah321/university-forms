<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\Submission;
use App\Models\SubmissionValue;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class StudentFormController extends Controller
{
    /**
     * عرض النموذج للطالب ديناميكياً
     */
    public function show($uuid)
    {
        $form = Form::where('uuid', $uuid)
                    ->with(['fields' => function($query) {
                        $query->orderBy('sort_order', 'asc');
                    }])
                    ->firstOrFail(); 

        if ($form->status !== 'published') {
            return abort(403, 'عذراً، هذا النموذج غير متاح للتسجيل حالياً (مسودة).');
        }

        $now = Carbon::now();
        if ($form->start_at && $now->lt(Carbon::parse($form->start_at))) {
            return abort(403, 'عذراً، التسجيل في هذا النشاط لم يبدأ بعد.');
        }
        
        if ($form->end_at && $now->gt(Carbon::parse($form->end_at))) {
            return abort(403, 'عذراً، تم إغلاق باب التسجيل في هذا النشاط لانتهاء الوقت المحدد.');
        }

        return view('student.forms.show', compact('form'));
    }

    // public function submit(Request $request, $uuid){
    //     $form = Form::where('uuid' , $uuid)->firstOrFail();
    //     if ($form->status !== 'published') {
    //         return abort(403, 'عذراً، هذا النموذج غير متاح للتسجيل حالياً (مسودة).');
    //     }
    //     $now = Carbon::now();
    //     if ($form->start_at && $now->lt(Carbon::parse($form->start_at))) {
    //         return abort(403, 'عذراً، التسجيل في هذا النشاط لم يبدأ بعد.');
    //     }
        
    //     if ($form->end_at && $now->gt(Carbon::parse($form->end_at))) {
    //         return abort(403, 'عذراً، تم إغلاق باب التسجيل في هذا النشاط لانتهاء الوقت المحدد.');
    //     }
    //     if($form->max_submissions && Submission::where('form_id' , $form->id)->count() >= $form->max_submissions){
    //         return abort(403, 'عذراً، انتهى عدد المسجلين.');
    //     }

    //     foreach($form->fields as $field){
    //         $value = $request->input("answers.{$field->id}");
    //         if($field->is_required && $field->field_type !== 'file' && empty($value)){
    //             return back()->withErrors(["answers.{$field->id}" => "الحقل ({$field->label}) مطلوب."])->withInput();
    //         }
    //         // file
    //         if ($field->field_type === 'file') {
    //             $hasFile = $request->hasFile("answers.{$field->id}");
                
    //             if ($field->is_required && !$hasFile) {
    //                 return back()->withErrors(["answers.{$field->id}" => "يجب رفع ملف للحقل ({$field->label})."])->withInput();
    //             }
    //         }

    //         // unique_check
    //         if ($field->unique_check && !empty($value)) {
    //             $exists = SubmissionValue::where('field_id', $field->id)
    //                 ->where('value', $value)
    //                 ->exists(); // تعيد true أو false بكفاءة عالية

    //             if ($exists) {
    //                 return back()->withErrors(["answers.{$field->id}" => "القيمة المدخلة في حقل ({$field->label}) مستخدمة من قبل."])->withInput();
    //             }
    //         }
    //     }
    //     $submission = Submission::create([
    //         'form_id' => $form->id,
    //         'ip_address' => $request->ip() ,
    //         'user_agent' => $request->header('User-Agent')
    //     ]); 

    //     foreach($form->fields as $field){
    //         $value = $request->input("answers.{$field->id}");
    //         if ($field->field_type === 'file' && $request->hasFile("answers.{$field->id}")) {
    //             $file = $request->file("answers.{$field->id}");
    //             // حفظ الملف في مجلد submissions داخل الـ storage
    //             $value = $file->store('submissions', 'public'); 
    //         }
    //         if (!empty($value)) {
    //             SubmissionValue::create([
    //                 'submission_id' => $submission->id,
    //                 'field_id' => $field->id,
    //                 'value' => $value
    //             ]);
    //         }
    //     }
    //     return redirect()->route('student.forms.success',['uuid' => $form->uuid]);
    // }

    /**
     * أنواع الملفات المسموح للطلاب برفعها
     */
    private const ALLOWED_FILE_TYPES = 'pdf,doc,docx,xls,xlsx,ppt,pptx,jpg,jpeg,png,zip';

    public function submit(Request $request, $uuid)
    {
        $form = Form::where('uuid', $uuid)->with('fields')->firstOrFail();

        if ($error = $this->availabilityError($form)) {
            return abort(403, $error);
        }

        if ($this->isFull($form)) {
            return abort(403, 'عذراً، اكتمل العدد الأقصى للمسجلين في هذا النشاط.');
        }

        $validationRules = [];
        $customAttributes = [];

        foreach ($form->fields as $field) {
            $ruleKey = "answers.{$field->id}";
            $rules = [$field->is_required ? 'required' : 'nullable'];

            switch ($field->field_type) {
                case 'email':
                    $rules[] = 'email';
                    $rules[] = 'max:255';
                    break;
                case 'number':
                    $rules[] = 'numeric';
                    break;
                case 'file':
                    $rules[] = 'file';
                    $rules[] = 'max:10240';
                    $rules[] = 'mimes:'.self::ALLOWED_FILE_TYPES;
                    break;
                case 'select':
                    $rules[] = 'string';
                    $rules[] = Rule::in($field->options ?? []);
                    break;
                case 'textarea':
                    $rules[] = 'string';
                    $rules[] = 'max:10000';
                    break;
                default:
                    $rules[] = 'string';
                    $rules[] = 'max:1000';
            }

            $validationRules[$ruleKey] = $rules;
            $customAttributes[$ruleKey] = $field->label;
        }

        $validated = $request->validate($validationRules, [], $customAttributes);
        $answers = $validated['answers'] ?? [];

        // رفع الملفات أولاً، وحذفها لاحقاً إذا فشل الحفظ
        $storedFiles = [];

        try {
            foreach ($form->fields as $field) {
                if ($field->field_type === 'file' && $request->hasFile("answers.{$field->id}")) {
                    $storedFiles[$field->id] = $request->file("answers.{$field->id}")->store('submissions', 's3');
                }
            }

            $result = DB::transaction(function () use ($form, $answers, $storedFiles, $request) {
                // قفل صف النموذج حتى لا يتجاوز طلبان متزامنان الحد الأقصى أو شرط عدم التكرار
                Form::whereKey($form->id)->lockForUpdate()->first();

                if ($this->isFull($form)) {
                    return ['error' => 'full'];
                }

                foreach ($form->fields as $field) {
                    $value = $answers[$field->id] ?? null;

                    if ($field->unique_check && $field->field_type !== 'file' && $value !== null && $value !== '') {
                        $exists = SubmissionValue::where('field_id', $field->id)
                            ->where('value', $value)
                            ->exists();

                        if ($exists) {
                            return ['error' => 'duplicate', 'field' => $field];
                        }
                    }
                }

                $submission = Submission::create([
                    'form_id' => $form->id,
                    'ip_address' => $request->ip(),
                    'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                ]);

                foreach ($form->fields as $field) {
                    $value = $field->field_type === 'file'
                        ? ($storedFiles[$field->id] ?? null)
                        : ($answers[$field->id] ?? null);

                    if ($value !== null && $value !== '') {
                        SubmissionValue::create([
                            'submission_id' => $submission->id,
                            'field_id' => $field->id,
                            'value' => $value,
                        ]);
                    }
                }

                return ['error' => null];
            });
        } catch (\Throwable $e) {
            report($e);
            $this->deleteFiles($storedFiles);

            return redirect()->back()
                ->withInput()
                ->withErrors(['global' => 'حدث خطأ غير متوقع أثناء حفظ البيانات، يرجى المحاولة مرة أخرى.']);
        }

        if ($result['error'] !== null) {
            $this->deleteFiles($storedFiles);

            if ($result['error'] === 'full') {
                return abort(403, 'عذراً، اكتمل العدد الأقصى للمسجلين في هذا النشاط.');
            }

            $field = $result['field'];

            return redirect()->back()
                ->withInput()
                ->withErrors(["answers.{$field->id}" => "القيمة المدخلة في حقل ({$field->label}) مستخدمة من قبل!"]);
        }

        return redirect()->route('student.forms.success', $form->uuid);
    }

    private function availabilityError(Form $form): ?string
    {
        if ($form->status !== 'published') {
            return 'عذراً، هذا النموذج غير متاح للتسجيل حالياً.';
        }

        $now = Carbon::now();

        if ($form->start_at && $now->lt(Carbon::parse($form->start_at))) {
            return 'عذراً، التسجيل لم يبدأ بعد.';
        }

        if ($form->end_at && $now->gt(Carbon::parse($form->end_at))) {
            return 'عذراً، تم إغلاق باب التسجيل لانتهاء الوقت.';
        }

        return null;
    }

    private function isFull(Form $form): bool
    {
        return $form->max_submissions
            && Submission::where('form_id', $form->id)->count() >= $form->max_submissions;
    }

    private function deleteFiles(array $paths): void
    {
        if (! $paths) {
            return;
        }

        try {
            Storage::disk('s3')->delete(array_values($paths));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function success($uuid)
    {
        $form = Form::where('uuid', $uuid)->firstOrFail();
        return view('student.forms.success', compact('form'));
    }
}