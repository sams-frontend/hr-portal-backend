<?php

namespace App\Http\Controllers\policy;

use App\Http\Controllers\Controller;
use App\Models\Policy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class PolicyController extends Controller
{
    /** Private disk: files are only reachable through download(), which requires login. */
    private const DISK = 'local';

    /**
     * List Company Policies
     *
     * Every policy in the order it was added. Available to every logged-in employee.
     * `file_name` is null when the policy has no document; otherwise get it from **Download Policy Document**.
     *
     * @group Company Policies
     * @authenticated
     *
     * @response 200 {
     *  "status": true,
     *  "data": [
     *    {"id": 1, "title": "Working Hours", "description": "The official working hours are from 9:00 AM to 6:30 PM, Monday to Friday.",
     *     "is_highlighted": false, "file_name": null, "updated_at": "2026-12-25T07:30:00.000000Z"},
     *    {"id": 20, "title": "Leave Policy 2027", "description": null,
     *     "is_highlighted": true, "file_name": "leave-policy-2027.pdf", "updated_at": "2026-12-25T07:35:00.000000Z"}
     *  ]
     * }
     * @response 401 scenario="Not logged in" {"error": "Access token missing"}
     */
    public function index()
    {
        return response()->json([
            'status' => true,
            'data' => Policy::orderBy('id')->get()->map(fn ($policy) => $this->format($policy)),
        ]);
    }

    /**
     * Add Company Policy
     *
     * Admin / Super Admin only. Send as `multipart/form-data`. A policy needs a `description`, a `file`, or both.
     *
     * @group Company Policies
     * @authenticated
     *
     * @bodyParam title string required Max 255 characters. Example: Leave Policy 2027
     * @bodyParam description string The policy text. Required when no file is sent. Example: Employees are entitled to 21 days of paid leave per year.
     * @bodyParam is_highlighted boolean Mark the policy as important. Send 1 or 0. Example: 1
     * @bodyParam file file PDF or Word document (.pdf, .doc, .docx, max 5 MB).
     *
     * @response 201 {
     *  "status": true,
     *  "message": "Policy added successfully",
     *  "data": {"id": 20, "title": "Leave Policy 2027", "description": "Employees are entitled to 21 days of paid leave per year.",
     *    "is_highlighted": true, "file_name": "leave-policy-2027.pdf", "updated_at": "2026-12-25T07:35:00.000000Z"}
     * }
     * @response 403 scenario="Not an Admin" {"status": false, "message": "Only an Admin can manage company policies"}
     * @response 422 scenario="Validation failed" {
     *  "status": false,
     *  "message": "Validation failed",
     *  "errors": {"description": ["Add a description or a file."]}
     * }
     */
    public function store(Request $request)
    {
        return $this->save($request, new Policy());
    }

    /**
     * Update Company Policy
     *
     * Admin / Super Admin only. Uses POST (not PUT) because it can include a file; send as `multipart/form-data`.
     * Fields left out keep their saved value. A new `file` replaces the old one, which is deleted;
     * send `remove_file` = 1 to remove the document without replacing it.
     *
     * @group Company Policies
     * @authenticated
     *
     * @urlParam id integer required Policy ID. Example: 1
     * @bodyParam title string Max 255 characters. Example: Working Hours
     * @bodyParam description string The policy text; send it empty to clear it. Example: The official working hours are from 9:30 AM to 6:30 PM.
     * @bodyParam is_highlighted boolean Send 1 or 0. Example: 0
     * @bodyParam file file PDF or Word document (.pdf, .doc, .docx, max 5 MB).
     * @bodyParam remove_file boolean Send 1 to remove the current document. Example: 0
     *
     * @response 200 {
     *  "status": true,
     *  "message": "Policy updated successfully",
     *  "data": {"id": 1, "title": "Working Hours", "description": "The official working hours are from 9:30 AM to 6:30 PM.",
     *    "is_highlighted": false, "file_name": null, "updated_at": "2026-12-25T07:40:00.000000Z"}
     * }
     * @response 403 scenario="Not an Admin" {"status": false, "message": "Only an Admin can manage company policies"}
     * @response 404 {"status": false, "message": "Policy not found"}
     * @response 422 scenario="Validation failed" {
     *  "status": false,
     *  "message": "Validation failed",
     *  "errors": {"title": ["The title field is required."]}
     * }
     */
    public function update(Request $request, int $id)
    {
        $policy = Policy::find($id);

        return $policy ? $this->save($request, $policy) : $this->notFound();
    }

    /**
     * Delete Company Policy
     *
     * Admin / Super Admin only. Also deletes its document. This cannot be undone.
     *
     * @group Company Policies
     * @authenticated
     *
     * @urlParam id integer required Policy ID. Example: 1
     *
     * @response 200 {"status": true, "message": "Policy deleted successfully"}
     * @response 403 scenario="Not an Admin" {"status": false, "message": "Only an Admin can manage company policies"}
     * @response 404 {"status": false, "message": "Policy not found"}
     */
    public function destroy(int $id)
    {
        $policy = Policy::find($id);
        if (! $policy) {
            return $this->notFound();
        }

        $policy->delete();
        $this->deleteFile($policy->file_path);

        return response()->json(['status' => true, 'message' => 'Policy deleted successfully']);
    }

    /**
     * Download Policy Document
     *
     * The policy's PDF or Word file. Available to every logged-in employee.
     * The response is a binary file, not JSON. In the browser, read it as a blob.
     *
     * @group Company Policies
     * @authenticated
     *
     * @urlParam id integer required Policy ID. Example: 20
     *
     * @response 200 scenario="The document" <<binary>> leave-policy-2027.pdf
     * @response 404 {"status": false, "message": "This policy has no document"}
     */
    public function download(int $id)
    {
        $policy = Policy::find($id);
        if (! $policy) {
            return $this->notFound();
        }
        if (! $policy->file_path || ! Storage::disk(self::DISK)->exists($policy->file_path)) {
            return response()->json(['status' => false, 'message' => 'This policy has no document'], 404);
        }

        return Storage::disk(self::DISK)->download($policy->file_path, $policy->file_name);
    }

    private function save(Request $request, Policy $policy)
    {
        $isNew = ! $policy->exists;

        $validator = Validator::make($request->all(), [
            'title' => [$isNew ? 'required' : 'sometimes', 'required', 'string', 'max:255'],
            'description' => 'nullable|string|max:20000',
            'is_highlighted' => 'nullable|boolean',
            'file' => 'nullable|file|mimes:pdf,doc,docx|max:5120',
            'remove_file' => 'nullable|boolean',
        ]);
        $validator->after(function ($validator) use ($request, $policy) {
            $description = $request->has('description') ? $request->input('description') : $policy->description;
            $hasFile = $request->hasFile('file') || ($policy->file_path && ! $request->boolean('remove_file'));
            if (blank($description) && ! $hasFile) {
                $validator->errors()->add('description', 'Add a description or a file.');
            }
        });
        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $policy->fill($request->only(['title', 'description']));
        if ($request->filled('is_highlighted')) {
            $policy->is_highlighted = $request->boolean('is_highlighted');
        }

        $oldFile = $policy->file_path;
        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $policy->file_path = $file->store('policies', self::DISK);
            $policy->file_name = $file->getClientOriginalName();
        } elseif ($request->boolean('remove_file')) {
            $policy->file_path = null;
            $policy->file_name = null;
        }
        $policy->updated_by = Auth::id();
        $policy->save();

        // Only after the new version is saved, so a failure never loses the current document.
        if ($oldFile !== $policy->file_path) {
            $this->deleteFile($oldFile);
        }

        return response()->json([
            'status' => true,
            'message' => $isNew ? 'Policy added successfully' : 'Policy updated successfully',
            'data' => $this->format($policy),
        ], $isNew ? 201 : 200);
    }

    private function deleteFile(?string $path): void
    {
        if ($path) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    private function notFound()
    {
        return response()->json(['status' => false, 'message' => 'Policy not found'], 404);
    }

    private function format(Policy $policy): array
    {
        return [
            'id' => $policy->id,
            'title' => $policy->title,
            'description' => $policy->description,
            'is_highlighted' => (bool) $policy->is_highlighted,
            'file_name' => $policy->file_name,
            'updated_at' => $policy->updated_at,
        ];
    }
}
