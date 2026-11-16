-- Ostento Academy: content management from the admin console on
-- ostentomedia-agency.com/academy/admin/.
--
-- Until now an administrator could change a course's title, summary, price
-- and status and add lessons, but could not create a course, edit its
-- description, outcomes, outline, requirements or cover, edit a lesson, or
-- choose the free sample, which lived in the website code. This adds:
--
--   * lessons.is_sample: one published lesson per course is its free sample,
--     readable by anyone through public.sample_lesson(slug).
--   * private.save_course: create a course or edit every detail of one.
--   * private.update_lesson: edit or reorder a lesson.
--   * private.set_sample_lesson: choose or clear a course's sample.
--   * The three sample lessons from the website code, copied in as samples.
--
-- Same pattern as the baseline: every write is a SECURITY DEFINER function
-- that re-checks private.is_admin() itself, with a thin public wrapper that
-- runs as the caller. No table grant changes, so no new direct write path.
begin;

alter table public.lessons add column is_sample boolean not null default false;
-- At most one sample per course, enforced by the database, not the console.
create unique index lessons_one_sample_per_course on public.lessons(course_id) where is_sample;

-- Shared limits for administrator text. Generous, but bounded, so a pasted
-- document cannot bloat every catalogue page.
create function private.check_text_list(p_items text[], p_label text, p_max_items integer, p_max_length integer)
returns text[] language plpgsql immutable set search_path = '' as $$
declare cleaned text[];
begin
 select coalesce(array_agg(btrim(item) order by n), '{}') into cleaned
 from unnest(coalesce(p_items, '{}')) with ordinality as t(item, n) where btrim(item) <> '';
 if cardinality(cleaned) > p_max_items then raise exception '% can have at most % items', p_label, p_max_items; end if;
 if exists (select 1 from unnest(cleaned) item where char_length(item) > p_max_length) then
  raise exception 'Each % item must be at most % characters', lower(p_label), p_max_length;
 end if;
 return cleaned;
end;
$$;
revoke all on function private.check_text_list(text[], text, integer, integer) from public, anon, authenticated;
grant execute on function private.check_text_list(text[], text, integer, integer) to authenticated;

-- Create (p_id null) or edit a course. Publishing, enrolment and price stay
-- with upsert_course, so the existing console keeps working unchanged. A new
-- course always starts unpublished, so it can be prepared before anyone sees it.
create function private.save_course(
 p_id uuid, p_slug text, p_title text, p_category text, p_level text, p_summary text, p_description text,
 p_cover text, p_outcomes text[], p_requirements text[], p_syllabus text[], p_sort_order integer
) returns jsonb language plpgsql security definer set search_path = '' as $$
declare saved uuid;
 v_slug text := lower(btrim(coalesce(p_slug, '')));
 v_title text := btrim(coalesce(p_title, ''));
 v_category text := btrim(coalesce(p_category, ''));
 v_level text := coalesce(nullif(btrim(coalesce(p_level, '')), ''), 'Foundation');
 v_summary text := btrim(coalesce(p_summary, ''));
 v_description text := btrim(coalesce(p_description, ''));
 v_cover text := btrim(coalesce(p_cover, ''));
begin
 if not private.is_admin() then raise exception 'Administrator access required'; end if;
 if v_slug !~ '^[a-z0-9]+(-[a-z0-9]+)*$' or char_length(v_slug) > 60 then
  raise exception 'The web address may use only lowercase letters, numbers and single hyphens (at most 60 characters)';
 end if;
 -- academy/<slug>-sample.html is the sample lesson's address.
 if v_slug ~ '-sample$' then raise exception 'The web address cannot end in -sample'; end if;
 if char_length(v_title) not between 2 and 120 then raise exception 'The title must be 2 to 120 characters'; end if;
 if char_length(v_category) not between 2 and 40 then raise exception 'The category must be 2 to 40 characters'; end if;
 if char_length(v_level) > 40 then raise exception 'The level must be at most 40 characters'; end if;
 if char_length(v_summary) not between 10 and 200 then raise exception 'The summary must be 10 to 200 characters'; end if;
 if char_length(v_description) not between 20 and 2000 then raise exception 'The description must be 20 to 2000 characters'; end if;
 -- Covers are the original images or files uploaded through the console.
 if v_cover !~ '^(/images/|uploads/covers/)[a-z0-9_-]+\.(webp|jpg|jpeg|png)$' then
  raise exception 'Upload a cover image';
 end if;
 if p_id is null then
  insert into public.courses(slug, title, category, level, summary, description, cover, outcomes, requirements, syllabus, sort_order, is_published, enrollment_open)
  values (v_slug, v_title, v_category, v_level, v_summary, v_description, v_cover,
   private.check_text_list(p_outcomes, 'What students will learn', 12, 200),
   private.check_text_list(p_requirements, 'What students need', 12, 200),
   private.check_text_list(p_syllabus, 'The course outline', 30, 200),
   coalesce(p_sort_order, 0), false, false)
  returning id into saved;
 else
  update public.courses set slug = v_slug, title = v_title, category = v_category, level = v_level,
   summary = v_summary, description = v_description, cover = v_cover,
   outcomes = private.check_text_list(p_outcomes, 'What students will learn', 12, 200),
   requirements = private.check_text_list(p_requirements, 'What students need', 12, 200),
   syllabus = private.check_text_list(p_syllabus, 'The course outline', 30, 200),
   sort_order = coalesce(p_sort_order, sort_order)
  where id = p_id returning id into saved;
  if saved is null then raise exception 'Course not found'; end if;
 end if;
 return jsonb_build_object('id', saved);
exception when unique_violation then
 raise exception 'Another course already uses that web address';
end;
$$;

-- Edit or reorder a lesson. Publishing stays with publish_lesson.
create function private.update_lesson(
 p_lesson_id uuid, p_title text, p_module_title text, p_position integer, p_body text, p_outcome text,
 p_practice text[], p_checklist text[], p_recall_question text, p_recall_answer text, p_tools text, p_is_required boolean
) returns jsonb language plpgsql security definer set search_path = '' as $$
begin
 if not private.is_admin() then raise exception 'Administrator access required'; end if;
 if p_position is null or p_position < 1 then raise exception 'The position must be 1 or more'; end if;
 update public.lessons set title = btrim(p_title), module_title = btrim(p_module_title), position = p_position,
  body = p_body, outcome = btrim(p_outcome),
  practice = private.check_text_list(p_practice, 'Practice steps', 12, 300),
  checklist = private.check_text_list(p_checklist, 'Checklist', 12, 200),
  recall_question = btrim(p_recall_question), recall_answer = btrim(p_recall_answer), tools = btrim(p_tools),
  is_required = coalesce(p_is_required, is_required)
 where id = p_lesson_id;
 if not found then raise exception 'Lesson not found'; end if;
 return jsonb_build_object('id', p_lesson_id);
exception when unique_violation then
 raise exception 'Another lesson in this course already has that position';
end;
$$;

-- Choose a course's free sample, or clear it with a null lesson. The sample
-- must belong to the course; it becomes public only while it is published.
create function private.set_sample_lesson(p_course_id uuid, p_lesson_id uuid)
returns jsonb language plpgsql security definer set search_path = '' as $$
begin
 if not private.is_admin() then raise exception 'Administrator access required'; end if;
 if p_lesson_id is not null and not exists (select 1 from public.lessons where id = p_lesson_id and course_id = p_course_id) then
  raise exception 'Lesson not found in this course';
 end if;
 update public.lessons set is_sample = false where course_id = p_course_id and is_sample and id is distinct from p_lesson_id;
 if p_lesson_id is not null then update public.lessons set is_sample = true where id = p_lesson_id; end if;
 return jsonb_build_object('course_id', p_course_id, 'lesson_id', p_lesson_id);
end;
$$;


revoke all on function
 private.save_course(uuid, text, text, text, text, text, text, text, text[], text[], text[], integer),
 private.update_lesson(uuid, text, text, integer, text, text, text[], text[], text, text, text, boolean),
 private.set_sample_lesson(uuid, uuid)
from public, anon, authenticated;
grant execute on function
 private.save_course(uuid, text, text, text, text, text, text, text, text[], text[], text[], integer),
 private.update_lesson(uuid, text, text, integer, text, text, text[], text[], text, text, text, boolean),
 private.set_sample_lesson(uuid, uuid)
to authenticated;
create function public.save_course(
 p_id uuid, p_slug text, p_title text, p_category text, p_level text, p_summary text, p_description text,
 p_cover text, p_outcomes text[], p_requirements text[], p_syllabus text[], p_sort_order integer
) returns jsonb language sql security invoker set search_path = '' as $$
 select private.save_course(p_id, p_slug, p_title, p_category, p_level, p_summary, p_description, p_cover, p_outcomes, p_requirements, p_syllabus, p_sort_order);
$$;
create function public.update_lesson(
 p_lesson_id uuid, p_title text, p_module_title text, p_position integer, p_body text, p_outcome text,
 p_practice text[], p_checklist text[], p_recall_question text, p_recall_answer text, p_tools text, p_is_required boolean
) returns jsonb language sql security invoker set search_path = '' as $$
 select private.update_lesson(p_lesson_id, p_title, p_module_title, p_position, p_body, p_outcome, p_practice, p_checklist, p_recall_question, p_recall_answer, p_tools, p_is_required);
$$;
create function public.set_sample_lesson(p_course_id uuid, p_lesson_id uuid) returns jsonb language sql security invoker set search_path = '' as $$
 select private.set_sample_lesson(p_course_id, p_lesson_id);
$$;
-- The one public read of lesson content: a published course's published
-- sample. Visitors have no access to the private schema, so this read runs
-- as its owner, and returns nothing else: never a draft, never another
-- lesson, never the video reference.
create function public.sample_lesson(p_course_slug text)
returns jsonb language sql stable security definer set search_path = '' as $$
 select to_jsonb(l) - 'video_asset_id' - 'is_required' - 'is_published'
 from public.lessons l join public.courses c on c.id = l.course_id
 where c.slug = p_course_slug and c.is_published and l.is_sample and l.is_published
 limit 1;
$$;
revoke all on function
 public.save_course(uuid, text, text, text, text, text, text, text, text[], text[], text[], integer),
 public.update_lesson(uuid, text, text, integer, text, text, text[], text[], text, text, text, boolean),
 public.set_sample_lesson(uuid, uuid),
 public.sample_lesson(text)
from public, anon, authenticated;
grant execute on function
 public.save_course(uuid, text, text, text, text, text, text, text, text[], text[], text[], integer),
 public.update_lesson(uuid, text, text, integer, text, text, text[], text[], text, text, text, boolean),
 public.set_sample_lesson(uuid, uuid)
to authenticated;
grant execute on function public.sample_lesson(text) to anon, authenticated;

-- The three sample lessons that lived in the website code, copied in so the
-- public samples carry on unchanged. Each goes after any lessons the course
-- already has, and is skipped if the course is missing or already has one.
insert into public.lessons(course_id, title, module_title, position, body, outcome, practice, checklist,
 recall_question, recall_answer, tools, is_required, is_published, is_sample)
select c.id, s.title, 'A taste of the course',
 coalesce((select max(position) from public.lessons l where l.course_id = c.id), 0) + 1,
 s.body, s.outcome, s.practice, s.checklist, s.recall_question, s.recall_answer, s.tools, false, true, true
from (values
 ('graphic-design', 'Give your design a clear starting point',
  $t$Before opening a design app, decide what someone should notice first. This is the starting point of visual hierarchy.

Imagine a poster for a fictional bakery’s weekend offer. The offer is the main message. The date and location support it. A short action tells the reader what to do next. If every element is equally loud, they compete.

Use size, contrast, position and spacing to guide attention. Make two quick versions of the same poster. Keep the words the same and change how you arrange them. Then step back: can you spot the offer immediately?$t$,
  'Sketch a layout that makes the most important message easy to find.',
  array['Invent one weekend offer for a fictional bakery.', 'Sketch two layouts in about ten minutes. Paper is fine.', 'Show one version to someone and ask what they noticed first.'],
  array['The offer is easy to find', 'Supporting details are grouped', 'There is one clear next action', 'The layout has room to breathe'],
  'Apart from making text bigger, what are two ways to draw attention to the main message?',
  'You could increase contrast, change its position, leave space around it, or group the supporting details away from it.',
  'Paper and a pen, or any drawing app.'),
 ('web-design-development', 'Start with the smallest screen',
  $t$Start by writing down what a visitor needs to do. For a course card, they need to recognise the course, understand its purpose and open the details. These needs give the layout its order.

Sketch one column: image, title, short description and an action. Let the content determine the height. A fixed height may look tidy with a short title but cut off a longer one.

If you are coding, use flexible widths and test with a long title. Add columns only when there is enough space to read and tap comfortably. A larger screen gives you more room; the visitor’s main goal stays the same.$t$,
  'Plan a course card that stays useful on a narrow screen.',
  array['Sketch a course card on a phone-sized rectangle.', 'Try both a short and a long course title.', 'If you have a computer, build the card and resize your browser.'],
  array['The next action is clear', 'Text fits without horizontal scrolling', 'The action is easy to tap', 'The content reads in a sensible order'],
  'Why test your layout with a long title?',
  'It reveals fragile height and width assumptions. A flexible layout should adapt to real content without clipping or hiding the action.',
  'Paper for planning. A computer and code editor for the optional build.'),
 ('digital-marketing', 'Give your campaign one clear job',
  $t$A campaign becomes easier to plan when it has one clear job. Start with a specific audience, a need and an action you want that audience to take.

For a fictional catering business, the audience might be local office managers who need lunch for a small meeting. The action could be requesting a menu and a quote. Content should help them decide whether to take that step.

Choose a measurement that is close to the objective. Likes can show a reaction, but quote requests are more relevant when the goal is enquiries. Review the result, then adjust the message or offer.$t$,
  'Write a campaign objective and choose a useful measurement.',
  array['Choose a fictional business and describe one audience.', 'Write one sentence that names the audience and desired action.', 'Draft three headlines and select one measurement.'],
  array['The audience is specific', 'The message addresses a real need', 'There is one clear action', 'The measurement matches the objective'],
  'How could a post get many likes and still miss the campaign goal?',
  'People may enjoy the post without taking the intended action. A campaign aimed at enquiries needs to measure relevant enquiries as well as engagement.',
  'A notebook or a notes app. No paid advertising needed.')
) as s(slug, title, body, outcome, practice, checklist, recall_question, recall_answer, tools)
join public.courses c on c.slug = s.slug
where not exists (select 1 from public.lessons l where l.course_id = c.id and l.is_sample);

commit;
