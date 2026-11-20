-- Ostento Academy: a public course outline for the course page.
--
-- Visitors see each published course's lesson list grouped by module, the
-- way a course catalogue shows "Course content": titles, order, which lesson
-- is the free sample and whether a lesson has video. Never the lesson text,
-- the exercises, the answers or the video reference.
--
-- Lessons are readable only by enrolled students (row level security), so this
-- read runs as its owner and returns only the fields above, for a published
-- course's published lessons. Same shape as public.sample_lesson.
begin;

create function public.course_outline(p_course_slug text)
returns jsonb language sql stable security definer set search_path = '' as $$
 select coalesce(jsonb_agg(jsonb_build_object(
   'title', l.title,
   'module_title', l.module_title,
   'position', l.position,
   'is_sample', l.is_sample,
   'has_video', l.video_asset_id is not null
  ) order by l.position), '[]'::jsonb)
 from public.lessons l join public.courses c on c.id = l.course_id
 where c.slug = p_course_slug and c.is_published and l.is_published;
$$;
revoke all on function public.course_outline(text) from public, anon, authenticated;
grant execute on function public.course_outline(text) to anon, authenticated;

commit;
