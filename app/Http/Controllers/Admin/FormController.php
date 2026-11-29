<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\SubmissionValue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FormController extends Controller
{
    private const FIELD_TYPES = 'text,number,email,tel,textarea,file,select';

    /**
     * عرض نماذج الأدمن الحالي مع عدد الردود لكل نموذج
     */
    public function index()
    {
        $forms = Form::ownedBy(Auth::id())
            ->withCount('submissions')
            ->orderBy('created_at', 'desc')
            ->get();

        return view('admin.forms.index', compact('forms'));
    }

    public function create()
    {
        return view('admin.forms.create');
    }

    public function store(Request $request)
    {
        $validatedData = $request->validate($this->rules());

        DB::transaction(function () use ($validatedData) {
            $form = Form::create([
                'title' => $validatedData['title'],
                'description' => $validatedData['description'] ?? null,
                'max_submissions' => $validatedData['max_submissions'] ?? null,
                'start_at' => $validatedData['start_at'] ?? null,
                'end_at' => $validatedData['end_at'] ?? null,
                'status' => $validatedData['status'],
                'created_by' => Auth::id(),
            ]);

            foreach (array_values($validatedData['fields']) as $index => $fieldData) {
                $form->fields()->create($this->fieldAttributes($fieldData, $index));
            }
        });

        return redirect()->route('dashboard')->with('success', 'تم إنشاء وتصميم النموذج بنجاح!');
    }

    public function show(string $id)
    {
        $form = Form::ownedBy(Auth::id())->with('fields')->findOrFail($id);

        return view('admin.forms.show', compact('form'));
    }

    public function edit(string $id)
    {
        $form = Form::ownedBy(Auth::id())
            ->with(['fields' => fn ($q) => $q->orderBy('sort_order')])
            ->findOrFail($id);

        return view('admin.forms.edit', compact('form'));
    }

    /**
     * تحديث النموذج: الحقول الموجودة تُحدَّث في مكانها (فتبقى إجابات الطلاب)،
     * الحقول الجديدة تُنشأ، والحقول التي حذفها الأدمن فقط هي التي تُحذف.
     */
    public function update(Request $request, string $id)
    {
        $form = Form::ownedBy(Auth::id())->with('fields')->findOrFail($id);

        $validatedData = $request->validate($this->rules() + [
            'fields.*.id' => 'nullable|integer',
        ]);

        $existingIds = $form->fields->pluck('id')->all();
        $filesToDelete = [];

        try {
            DB::transaction(function () use ($form, $validatedData, $existingIds, &$filesToDelete) {
                $form->update([
                    'title' => $validatedData['title'],
                    'description' => $validatedData['description'] ?? null,
                    'max_submissions' => $validatedData['max_submissions'] ?? null,
                    'start_at' => $validatedData['start_at'] ?? null,
                    'end_at' => $validatedData['end_at'] ?? null,
                    'status' => $validatedData['status'],
                ]);

                $keptIds = [];

                foreach (array_values($validatedData['fields']) as $index => $fieldData) {
                    $attributes = $this->fieldAttributes($fieldData, $index);
                    $fieldId = isset($fieldData['id']) ? (int) $fieldData['id'] : null;

                    if ($fieldId && in_array($fieldId, $existingIds, true)) {
                        $form->fields->find($fieldId)->update($attributes);
                        $keptIds[] = $fieldId;
                    } else {
                        $form->fields()->create($attributes);
                    }
                }

                $removedIds = array_diff($existingIds, $keptIds);

                if ($removedIds) {
                    $filesToDelete = $this->filePathsFor(
                        SubmissionValue::whereIn('field_id', $removedIds)
                    );
                    $form->fields()->whereKey($removedIds)->delete();
                }
            });
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back()
                ->withInput()
                ->withErrors(['global' => 'حدث خطأ أثناء حفظ التعديلات، يرجى المحاولة مرة أخرى.']);
        }

        $this->deleteStoredFiles($filesToDelete);

        return redirect()->route('forms.index')->with('success', 'تم تحديث النموذج وحقوله بنجاح!');
    }

    public function destroy(string $id)
    {
        $form = Form::ownedBy(Auth::id())->findOrFail($id);

        $filesToDelete = $this->filePathsFor(
            SubmissionValue::whereIn('submission_id', $form->submissions()->select('id'))
        );

        $form->delete();

        $this->deleteStoredFiles($filesToDelete);

        return redirect()->route('dashboard')->with('success', 'تم حذف النموذج بنجاح!');
    }

    private function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'max_submissions' => 'nullable|integer|min:1',
            'start_at' => 'nullable|date',
            'end_at' => 'nullable|date|after_or_equal:start_at',
            'status' => 'required|in:published,draft',

            'fields' => 'required|array|min:1',
            'fields.*.label' => 'required|string|max:255',
            'fields.*.field_type' => 'required|in:'.self::FIELD_TYPES,
            'fields.*.options' => 'nullable|string',
            'fields.*.placeholder' => 'nullable|string|max:255',
            'fields.*.help_text' => 'nullable|string|max:255',
            'fields.*.is_required' => 'nullable',
            'fields.*.unique_check' => 'nullable',
        ];
    }

    private function fieldAttributes(array $fieldData, int $index): array
    {
        // "أ, ب, ج" تتحول إلى ["أ", "ب", "ج"]
        $options = null;
        if ($fieldData['field_type'] === 'select' && ! empty($fieldData['options'])) {
            $options = array_values(array_filter(array_map('trim', explode(',', $fieldData['options'])), 'strlen'));
        }

        return [
            'label' => $fieldData['label'],
            'field_type' => $fieldData['field_type'],
            'is_required' => ! empty($fieldData['is_required']),
            'unique_check' => ! empty($fieldData['unique_check']),
            'options' => $options,
            'placeholder' => $fieldData['placeholder'] ?? null,
            'help_text' => $fieldData['help_text'] ?? null,
            'sort_order' => $index,
        ];
    }

    /**
     * مسارات الملفات المرفوعة ضمن مجموعة من الإجابات
     */
    private function filePathsFor($valuesQuery): array
    {
        return $valuesQuery
            ->whereHas('field', fn ($q) => $q->where('field_type', 'file'))
            ->pluck('value')
            ->filter()
            ->all();
    }

    private function deleteStoredFiles(array $paths): void
    {
        if (! $paths) {
            return;
        }

        try {
            Storage::disk('s3')->delete($paths);
        } catch (\Throwable $e) {
            // لا نُفشل العملية بسبب التخزين، لكن نسجل الخطأ للمتابعة
            report($e);
        }
    }
}
