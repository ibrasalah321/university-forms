<?php

namespace Tests\Feature;

use App\Models\Form;
use App\Models\Submission;
use App\Models\SubmissionValue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FormSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3');
        $this->owner = User::factory()->create();
        $this->other = User::factory()->create();
    }

    private function makeForm(array $attributes = [], array $fields = null): Form
    {
        $form = Form::create($attributes + [
            'title' => 'Hackathon',
            'status' => 'published',
            'created_by' => $this->owner->id,
        ]);

        foreach ($fields ?? [['label' => 'Name', 'field_type' => 'text']] as $i => $field) {
            $form->fields()->create($field + ['sort_order' => $i]);
        }

        return $form->load('fields');
    }

    private function submit(Form $form, array $answers)
    {
        return $this->post(route('student.forms.submit', $form->uuid), ['answers' => $answers]);
    }

    public function test_admin_cannot_access_another_admins_form(): void
    {
        $form = $this->makeForm();

        $this->actingAs($this->other);

        $this->get(route('forms.show', $form->id))->assertNotFound();
        $this->get(route('forms.edit', $form->id))->assertNotFound();
        $this->get(route('forms.submissions', $form->id))->assertNotFound();
        $this->get(route('forms.submissions.export', $form->id))->assertNotFound();
        $this->delete(route('forms.destroy', $form->id))->assertNotFound();

        $this->assertDatabaseHas('forms', ['id' => $form->id]);
    }

    public function test_owner_can_access_own_form(): void
    {
        $form = $this->makeForm();

        $this->actingAs($this->owner)
            ->get(route('forms.edit', $form->id))
            ->assertOk();
    }

    public function test_updating_a_form_keeps_existing_answers(): void
    {
        $form = $this->makeForm([], [
            ['label' => 'Name', 'field_type' => 'text'],
            ['label' => 'Major', 'field_type' => 'text'],
        ]);
        [$name, $major] = $form->fields;

        $this->submit($form, [$name->id => 'Sara', $major->id => 'CS'])->assertRedirect();

        $this->actingAs($this->owner)->put(route('forms.update', $form->id), [
            'title' => 'Hackathon 2',
            'status' => 'published',
            'fields' => [
                ['id' => $name->id, 'label' => 'Full name', 'field_type' => 'text'],
                ['label' => 'Phone', 'field_type' => 'tel'],
            ],
        ])->assertRedirect(route('forms.index'));

        $this->assertDatabaseHas('form_fields', ['id' => $name->id, 'label' => 'Full name']);
        $this->assertDatabaseHas('submission_values', ['field_id' => $name->id, 'value' => 'Sara']);
        $this->assertDatabaseMissing('form_fields', ['id' => $major->id]);
        $this->assertDatabaseHas('form_fields', ['form_id' => $form->id, 'label' => 'Phone']);
    }

    public function test_update_cannot_hijack_a_field_of_another_form(): void
    {
        $form = $this->makeForm();
        $foreign = Form::create(['title' => 'Other', 'status' => 'draft', 'created_by' => $this->other->id]);
        $foreignField = $foreign->fields()->create(['label' => 'Secret', 'field_type' => 'text']);

        $this->actingAs($this->owner)->put(route('forms.update', $form->id), [
            'title' => 'X',
            'status' => 'draft',
            'fields' => [['id' => $foreignField->id, 'label' => 'Hacked', 'field_type' => 'text']],
        ]);

        $this->assertDatabaseHas('form_fields', ['id' => $foreignField->id, 'label' => 'Secret', 'form_id' => $foreign->id]);
    }

    public function test_student_cannot_upload_html_file(): void
    {
        $form = $this->makeForm([], [['label' => 'CV', 'field_type' => 'file']]);
        $field = $form->fields->first();

        $this->submit($form, [$field->id => UploadedFile::fake()->create('x.html', 1, 'text/html')])
            ->assertSessionHasErrors("answers.{$field->id}");

        $this->assertSame(0, Submission::count());
    }

    public function test_student_can_upload_pdf_and_admin_downloads_it_as_attachment(): void
    {
        $form = $this->makeForm([], [['label' => 'CV', 'field_type' => 'file']]);
        $field = $form->fields->first();

        $this->submit($form, [$field->id => UploadedFile::fake()->create('cv.pdf', 50, 'application/pdf')])
            ->assertRedirect(route('student.forms.success', $form->uuid));

        $value = SubmissionValue::firstOrFail();
        Storage::disk('s3')->assertExists($value->value);

        $this->actingAs($this->other)->get(route('forms.submissions.file', $value->id))->assertNotFound();

        $response = $this->actingAs($this->owner)->get(route('forms.submissions.file', $value->id));
        $response->assertOk();
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
    }

    public function test_deleting_form_removes_uploaded_files_from_s3(): void
    {
        $form = $this->makeForm([], [['label' => 'CV', 'field_type' => 'file']]);
        $field = $form->fields->first();

        $this->submit($form, [$field->id => UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf')]);
        $path = SubmissionValue::firstOrFail()->value;

        $this->actingAs($this->owner)->delete(route('forms.destroy', $form->id))->assertRedirect();

        Storage::disk('s3')->assertMissing($path);
        $this->assertDatabaseMissing('forms', ['id' => $form->id]);
    }

    public function test_max_submissions_is_enforced(): void
    {
        $form = $this->makeForm(['max_submissions' => 1]);
        $field = $form->fields->first();

        $this->submit($form, [$field->id => 'A'])->assertRedirect();
        $this->submit($form, [$field->id => 'B'])->assertForbidden();

        $this->assertSame(1, Submission::count());
    }

    public function test_unique_check_rejects_duplicates(): void
    {
        $form = $this->makeForm([], [['label' => 'ID', 'field_type' => 'text', 'unique_check' => true]]);
        $field = $form->fields->first();

        $this->submit($form, [$field->id => '441'])->assertRedirect(route('student.forms.success', $form->uuid));
        $this->submit($form, [$field->id => '441'])->assertSessionHasErrors("answers.{$field->id}");

        $this->assertSame(1, Submission::count());
    }

    public function test_select_answer_must_be_one_of_the_options(): void
    {
        $form = $this->makeForm([], [['label' => 'Major', 'field_type' => 'select', 'options' => ['CS', 'EE']]]);
        $field = $form->fields->first();

        $this->submit($form, [$field->id => 'Hacked'])->assertSessionHasErrors("answers.{$field->id}");
        $this->submit($form, [$field->id => 'CS'])->assertRedirect(route('student.forms.success', $form->uuid));
    }

    public function test_csv_export_neutralises_formulas(): void
    {
        $form = $this->makeForm();
        $field = $form->fields->first();

        $this->submit($form, [$field->id => '=HYPERLINK("http://evil")']);

        $csv = $this->actingAs($this->owner)
            ->get(route('forms.submissions.export', $form->id))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $this->owner->email, 'password' => 'wrong']);
        }

        $this->post('/login', ['email' => $this->owner->email, 'password' => 'wrong'])
            ->assertStatus(429);
    }
}
