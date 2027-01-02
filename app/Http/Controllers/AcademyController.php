<?php

namespace App\Http\Controllers;

use App\Models\AcademyCourse;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class AcademyController extends Controller
{
    public function index(): View|RedirectResponse
    {
        $teamId = auth()->user()?->currentTeam?->id;
        if (! $teamId)
        {
            return redirect('/dashboard');
        }

        $courses = AcademyCourse::query()
            ->published()
            ->forTeam((int) $teamId)
            ->with(['chapters.lessons', 'category', 'language'])
            ->orderBy('order')
            ->get();

        $categoryOptions = $courses
            ->pluck('category.name')
            ->filter()
            ->unique()
            ->sort()
            ->mapWithKeys(fn (string $name): array => [$name => $name])
            ->all();

        return view('academy.index', compact('courses', 'categoryOptions'));
    }

    public function courseDetails(?int $id = null): View
    {
        $course = $id
            ? AcademyCourse::query()->with(['chapters.lessons', 'category', 'language'])->find($id)
            : null;

        if ($course)
        {
            return $this->showCourseFromDatabase($course);
        }

        return $this->showStaticCourse($id);
    }

    private function showCourseFromDatabase(AcademyCourse $course): View
    {
        $firstLesson = $course->chapters->first()?->lessons->first();
        $courseData = [
            'id' => $course->id,
            'title' => $course->title,
            'instructor' => $course->instructor_name,
            'instructor_title' => $course->instructor_title,
            'category' => $course->category?->name ?? 'Sin categoría',
            'skill_level' => $course->skill_level,
            'students' => $course->students_count,
            'languages' => $course->language?->name ?? 'Español',
            'captions' => $course->has_captions ? 'Yes' : 'No',
            'lectures' => $course->lectures_count,
            'video_duration' => $course->total_duration.' minutes',
            'description' => $course->description,
            'video_url' => $firstLesson?->full_video_url ?? 'https://cdn.plyr.io/static/demo/View_From_A_Blue_Moon_Trailer-576p.mp4',
            'video_poster' => $firstLesson?->video_poster ?? 'https://cdn.plyr.io/static/demo/View_From_A_Blue_Moon_Trailer-HD.jpg',
        ];

        $chapters = $course->chapters->map(function ($chapter): array
        {
            $completedLessons = $chapter->lessons->filter(function ($lesson): bool
            {
                return $lesson->isCompletedByUser((int) auth()->id());
            })->count();

            return [
                'title' => $chapter->title,
                'progress' => $completedLessons.' / '.$chapter->lessons_count,
                'duration' => $chapter->total_duration.' min',
                'lessons' => $chapter->lessons->map(function ($lesson): array
                {
                    return [
                        'id' => $lesson->id,
                        'title' => $lesson->title,
                        'duration' => $lesson->duration_minutes.' min',
                        'completed' => $lesson->isCompletedByUser((int) auth()->id()),
                        'video_url' => $lesson->full_video_url ?? '',
                        'video_poster' => $lesson->video_poster ?? '',
                    ];
                })->toArray(),
            ];
        })->toArray();

        return view('academy.course-details', [
            'course' => $courseData,
            'chapters' => $chapters,
        ]);
    }

    private function showStaticCourse(?int $id): View
    {
        $course = [
            'id' => $id ?? 1,
            'title' => 'UI/UX Basic Fundamentals',
            'instructor' => 'Devonne Wallbridge',
            'instructor_title' => 'Web Developer, Designer, and Teacher',
            'category' => 'UI/UX',
            'skill_level' => 'All Levels',
            'students' => 38815,
            'languages' => 'English',
            'captions' => 'Yes',
            'lectures' => 19,
            'video_duration' => '1.5 total hours',
            'description' => 'Learn web design in 1 hour with 25+ simple-to-use rules and guidelines — tons of amazing web design resources included!',
            'video_url' => 'https://cdn.plyr.io/static/demo/View_From_A_Blue_Moon_Trailer-576p.mp4',
            'video_poster' => 'https://cdn.plyr.io/static/demo/View_From_A_Blue_Moon_Trailer-HD.jpg',
        ];

        $chapters = [
            [
                'title' => 'Course Content',
                'progress' => '2 / 5',
                'duration' => '4.4 min',
                'lessons' => [
                    ['id' => null, 'title' => '1. Welcome to this course', 'duration' => '2.4 min', 'completed' => true, 'video_url' => '', 'video_poster' => ''],
                    ['id' => null, 'title' => '2. Watch before you start', 'duration' => '4.8 min', 'completed' => true, 'video_url' => '', 'video_poster' => ''],
                    ['id' => null, 'title' => '3. Basic design theory', 'duration' => '5.9 min', 'completed' => false, 'video_url' => '', 'video_poster' => ''],
                    ['id' => null, 'title' => '4. Basic fundamentals', 'duration' => '3.6 min', 'completed' => false, 'video_url' => '', 'video_poster' => ''],
                    ['id' => null, 'title' => '5. What is ui/ux', 'duration' => '10.6 min', 'completed' => false, 'video_url' => '', 'video_poster' => ''],
                ],
            ],
        ];

        return view('academy.course-details', [
            'course' => $course,
            'chapters' => $chapters,
        ]);
    }
}
