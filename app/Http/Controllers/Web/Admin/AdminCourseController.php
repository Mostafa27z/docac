<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\User;
use App\Models\Category;
use App\Models\Subcategory;
use App\Models\ChildSubcategory;
use App\Services\BunnyStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminCourseController extends Controller
{
    protected BunnyStorageService $bunnyStorage;

    public function __construct(BunnyStorageService $bunnyStorage)
    {
        $this->bunnyStorage = $bunnyStorage;
    }

    public function index(Request $request)
    {
        $query = Course::with(['instructor', 'category', 'subcategory', 'childSubcategory']);

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }
        if ($request->filled('subcategory_id')) {
            $query->where('subcategory_id', $request->subcategory_id);
        }
        if ($request->filled('child_subcategory_id')) {
            $query->where('child_subcategory_id', $request->child_subcategory_id);
        }

        $courses = $query->latest()->get();
        $instructors = User::where('role', 'instructor')->where('status', 'active')->get();
        $categories = Category::with(['subcategories.childSubcategories'])->get();

        return view('admin.courses.index', compact('courses', 'instructors', 'categories'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'type' => 'required|in:recorded,live,mixed',
            'price' => 'required|numeric|min:0',
            'instructor_id' => 'required|exists:users,id',
            'category_id' => 'nullable|exists:categories,id',
            'subcategory_id' => 'nullable|exists:subcategories,id',
            'child_subcategory_id' => 'nullable|exists:child_subcategories,id',
            'thumbnail_file' => 'nullable|image|max:10240',
            'thumbnail' => 'nullable|image|max:10240',
            'allowed' => 'nullable|boolean',
        ]);

        $file = $request->file('thumbnail_file') ?? $request->file('thumbnail') ?? $request->file('image');
        $thumbnail = null;

        if ($file) {
            $thumbnail = $this->bunnyStorage->uploadFile($file, 'courses/thumbnails');
            \Illuminate\Support\Facades\Log::info("AdminCourseController store: Uploaded thumbnail.", ['path' => $thumbnail]);
        }

        $course = Course::create([
            'instructor_id' => $validated['instructor_id'],
            'category_id' => $validated['category_id'] ?? null,
            'subcategory_id' => $validated['subcategory_id'] ?? null,
            'child_subcategory_id' => $validated['child_subcategory_id'] ?? null,
            'title' => $validated['title'],
            'slug' => Str::slug($validated['title']) . '-' . Str::random(4),
            'description' => $validated['description'],
            'type' => $validated['type'],
            'price' => $validated['price'],
            'thumbnail' => $thumbnail,
            'status' => 'draft',
            'allowed' => $request->has('allowed') ? $request->boolean('allowed') : true,
        ]);

        return redirect()->route('instructor.courses.manage', $course->id)->with('success', 'تم إنشاء الكورس وتعيين المحاضر بنجاح، يمكنك الآن إضافة المنهج والدروس.');
    }

    public function update(Request $request, Course $course)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'type' => 'required|in:recorded,live,mixed',
            'price' => 'required|numeric|min:0',
            'instructor_id' => 'required|exists:users,id',
            'category_id' => 'nullable|exists:categories,id',
            'subcategory_id' => 'nullable|exists:subcategories,id',
            'child_subcategory_id' => 'nullable|exists:child_subcategories,id',
            'thumbnail_file' => 'nullable|image|max:10240',
            'thumbnail' => 'nullable|image|max:10240',
            'allowed' => 'nullable|boolean',
        ]);

        $updateData = [
            'title' => $validated['title'],
            'description' => $validated['description'],
            'type' => $validated['type'],
            'price' => $validated['price'],
            'instructor_id' => $validated['instructor_id'],
            'category_id' => $validated['category_id'] ?? null,
            'subcategory_id' => $validated['subcategory_id'] ?? null,
            'child_subcategory_id' => $validated['child_subcategory_id'] ?? null,
            'allowed' => $request->boolean('allowed'),
        ];

        $file = $request->file('thumbnail_file') ?? $request->file('thumbnail') ?? $request->file('image');
        if ($file) {
            $thumbnail = $this->bunnyStorage->uploadFile($file, 'courses/thumbnails');
            if ($thumbnail) {
                $updateData['thumbnail'] = $thumbnail;
                \Illuminate\Support\Facades\Log::info("AdminCourseController update: Updated course thumbnail.", [
                    'course_id' => $course->id,
                    'thumbnail' => $thumbnail
                ]);
            }
        }

        $course->update($updateData);

        return redirect()->back()->with('success', 'تم تحديث بيانات الكورس والمحاضر والتصنيفات بنجاح.');
    }

    public function allowForAll(Course $course)
    {
        $now = now();
        $price = $course->price ?? 0.00;
        $newCount = 0;
        $reactivatedCount = 0;

        DB::transaction(function () use ($course, $now, $price, &$newCount, &$reactivatedCount) {
            // 1. Reactivate any existing non-active enrollments in a single query
            $reactivatedCount = CourseEnrollment::where('course_id', $course->id)
                ->where('status', '!=', 'active')
                ->whereHas('student', function ($query) {
                    $query->where('role', 'student');
                })
                ->update([
                    'status' => 'active',
                    'payment_status' => 'fully_paid',
                    'paid_amount' => $price,
                    'updated_at' => $now,
                ]);

            // 2. Bulk insert missing student enrollments in chunks of 500
            User::where('role', 'student')
                ->whereDoesntHave('enrollments', function ($query) use ($course) {
                    $query->where('course_id', $course->id);
                })
                ->select('id')
                ->chunkById(500, function ($students) use ($course, $now, $price, &$newCount) {
                    $rows = [];
                    foreach ($students as $student) {
                        $rows[] = [
                            'course_id' => $course->id,
                            'student_id' => $student->id,
                            'status' => 'active',
                            'total_price' => $price,
                            'paid_amount' => $price,
                            'payment_status' => 'fully_paid',
                            'progress_percentage' => 0.00,
                            'enrolled_at' => $now,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }

                    if (!empty($rows)) {
                        CourseEnrollment::insert($rows);
                        $newCount += count($rows);
                    }
                });
        });

        $message = "تم تفعيل الاشتراك للجميع في كورس ({$course->title}): إضافة {$newCount} طالب جديد";
        if ($reactivatedCount > 0) {
            $message .= " وإعادة تنشيط {$reactivatedCount} اشتراك سابق";
        }
        $message .= '.';

        return redirect()->back()->with('success', $message);
    }

    public function destroy(Course $course)
    {
        $course->delete();
        return redirect()->route('admin.courses.index')->with('success', 'تم حذف الكورس بنجاح.');
    }
}
