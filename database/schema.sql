-- Ostento Academy production baseline.
-- Apply to a clean, dedicated project and keep subsequent changes in migrations.
-- All amounts are integer minor units. Payment provider verification is a launch gate.
begin;
create schema if not exists private;
revoke all on schema private from public;
grant usage on schema private to authenticated;
create sequence private.student_number_seq;
revoke all on sequence private.student_number_seq from public, anon, authenticated;

create table public.profiles (
 id uuid primary key references auth.users(id) on delete cascade,
 full_name text not null check (char_length(full_name) between 2 and 120),
 phone text not null default '' check (char_length(phone) <= 22),
 student_number text not null unique,
 role text not null default 'student' check(role in ('student','admin')),
 created_at timestamptz not null default now()
);
create table public.courses (
 id uuid primary key default gen_random_uuid(),
 slug text not null unique check (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
 title text not null check(char_length(title) between 2 and 120),
 category text not null,
 summary text not null,
 description text not null,
 cover text not null,
 level text not null default 'Foundation',
 outcomes text[] not null default '{}',
 requirements text[] not null default '{}',
 syllabus text[] not null default '{}',
 price_minor bigint check(price_minor > 0 and price_minor <= 1000000000),
 currency text not null default 'ZMW' check(currency ~ '^[A-Z]{3}$'),
 access_days integer check(access_days > 0),
 enrollment_open boolean not null default false,
 is_published boolean not null default false,
 sort_order integer not null default 0,
 created_at timestamptz not null default now(),
 -- A course may open free (no price) or paid, but never while unpublished.
 check (not enrollment_open or is_published)
);
create table public.lessons (
 id uuid primary key default gen_random_uuid(),
 course_id uuid not null references public.courses(id) on delete restrict,
 title text not null check(char_length(title) between 2 and 160),
 module_title text not null,
 position integer not null check(position > 0),
 body text not null,
 outcome text not null,
 practice text[] not null default '{}',
 checklist text[] not null default '{}',
 recall_question text not null,
 recall_answer text not null,
 tools text not null,
 video_asset_id uuid,
 is_required boolean not null default true,
 is_published boolean not null default false,
 unique(course_id,position)
);
create table private.video_assets (
 id uuid primary key default gen_random_uuid(),
 provider text not null,
 provider_asset_id text not null,
 protection text not null check(protection in ('signed','drm')),
 ready boolean not null default false,
 created_at timestamptz not null default now(),
 unique(provider,provider_asset_id)
);
alter table public.lessons add constraint lessons_video_asset_fk foreign key(video_asset_id) references private.video_assets(id);
create table public.orders (
 id uuid primary key default gen_random_uuid(),
 user_id uuid not null references public.profiles(id) on delete restrict,
 course_id uuid not null references public.courses(id) on delete restrict,
 amount_minor bigint not null check(amount_minor > 0),
 currency text not null check(currency ~ '^[A-Z]{3}$'),
 status text not null default 'pending' check(status in ('pending','paid','failed','refunded','cancelled')),
 created_at timestamptz not null default now(),
 unique(id,user_id,course_id,amount_minor,currency)
);
create table private.verified_payments (
 id uuid primary key default gen_random_uuid(),
 order_id uuid not null unique,
 user_id uuid not null,
 course_id uuid not null,
 amount_minor bigint not null,
 currency text not null,
 provider text not null,
 provider_reference text not null,
 verified_at timestamptz not null default now(),
 unique(provider,provider_reference),
 unique(id,user_id,course_id),
 foreign key(order_id,user_id,course_id,amount_minor,currency) references public.orders(id,user_id,course_id,amount_minor,currency)
);
create table public.enrollments (
 id uuid primary key default gen_random_uuid(),
 user_id uuid not null references public.profiles(id) on delete restrict,
 course_id uuid not null references public.courses(id) on delete restrict,
 verified_payment_id uuid,
 source text not null default 'payment' check(source in ('payment','grant')),
 status text not null default 'active' check(status in ('active','revoked')),
 expires_at timestamptz,
 created_at timestamptz not null default now(),
 unique(user_id,course_id),
 -- A paid enrolment must name its verified payment. A grant must not have one.
 check ((source='payment') = (verified_payment_id is not null)),
 -- MATCH SIMPLE: a null verified_payment_id satisfies this without weakening
 -- the paid path, where all three columns are present and must agree.
 foreign key(verified_payment_id,user_id,course_id) references private.verified_payments(id,user_id,course_id)
);
create table public.lesson_progress (
 user_id uuid not null references public.profiles(id) on delete cascade,
 lesson_id uuid not null references public.lessons(id) on delete restrict,
 completed_at timestamptz,
 practice_done boolean not null default false,
 -- Per-item checklist state, so a partly finished exercise survives a reload.
 checklist_done boolean[] not null default '{}',
 position_seconds integer not null default 0 check(position_seconds >= 0),
 primary key(user_id,lesson_id)
);
create table public.certificates (
 id uuid primary key default gen_random_uuid(),
 user_id uuid not null references public.profiles(id) on delete restrict,
 course_id uuid not null references public.courses(id) on delete restrict,
 student_name text not null,
 student_number text not null,
 course_title text not null,
 issued_at timestamptz not null default now(),
 revoked_at timestamptz,
 unique(user_id,course_id)
);
create table public.course_reviews (
 id uuid primary key default gen_random_uuid(),
 course_id uuid not null references public.courses(id) on delete cascade,
 student_id uuid not null references public.profiles(id) on delete cascade,
 rating smallint not null check(rating between 1 and 5),
 comment text not null check(char_length(btrim(comment)) between 20 and 800),
 reviewer_name text not null check(char_length(reviewer_name) between 1 and 80),
 status text not null default 'pending' check(status in ('pending','approved','rejected')),
 created_at timestamptz not null default now(),
 updated_at timestamptz not null default now(),
 unique(student_id,course_id)
);
create index lessons_course_idx on public.lessons(course_id,is_published);
create index orders_user_idx on public.orders(user_id,created_at desc);
create index orders_course_idx on public.orders(course_id);
create index enrollments_course_idx on public.enrollments(course_id);
create index progress_lesson_idx on public.lesson_progress(lesson_id);
create index certificates_course_idx on public.certificates(course_id);
create index course_reviews_course_idx on public.course_reviews(course_id);
create index course_reviews_student_idx on public.course_reviews(student_id);
create index course_reviews_approved_idx on public.course_reviews(created_at desc)
 where status='approved';
create index lessons_video_asset_idx on public.lessons(video_asset_id);
create index enrollments_payment_idx on public.enrollments(verified_payment_id,user_id,course_id);
create index verified_payments_order_match_idx on private.verified_payments(order_id,user_id,course_id,amount_minor,currency);
create index verified_payments_course_idx on private.verified_payments(course_id);
create index verified_payments_user_idx on private.verified_payments(user_id);

-- Server-side throttling for the authentication routes. Written only with the
-- secret key, so no browser role can read, write or probe these counters.
create table private.rate_limits (
 bucket text primary key,
 attempts integer not null default 0,
 window_start timestamptz not null default now()
);
create index rate_limits_window_idx on private.rate_limits(window_start);

-- The caller must still have a real, verified user and a current Auth session.
create function private.verified() returns boolean language sql stable security definer set search_path = '' as $$
 select auth.uid() is not null
 and exists(select 1 from auth.users u where u.id=auth.uid() and u.email_confirmed_at is not null and coalesce(u.is_anonymous,false)=false)
 and exists(select 1 from auth.sessions s where s.user_id=auth.uid() and s.id::text=auth.jwt()->>'session_id');
$$;
create function private.is_admin() returns boolean language sql stable security definer set search_path = '' as $$
 select auth.uid() is not null and private.verified() and exists(select 1 from public.profiles p where p.id=auth.uid() and p.role='admin');
$$;
create function private.has_access(p_course_id uuid) returns boolean language sql stable security definer set search_path = '' as $$
 select auth.uid() is not null and private.verified() and exists(
 select 1 from public.enrollments e where e.user_id=auth.uid() and e.course_id=p_course_id and e.status='active' and (e.expires_at is null or e.expires_at>now()));
$$;
revoke all on function private.verified(), private.is_admin(), private.has_access(uuid) from public,anon,authenticated;
grant execute on function private.verified(), private.is_admin(), private.has_access(uuid) to authenticated;

-- Students submit through a narrow function. Direct review writes remain blocked.
create function private.submit_course_review(p_course_id uuid,p_rating smallint,p_comment text) returns jsonb language plpgsql security definer set search_path = '' as $$
declare clean_comment text; display_name text; review_id uuid;
begin
 if auth.uid() is null or not private.verified() then raise exception 'Verified sign-in required'; end if;
 if not private.has_access(p_course_id) then raise exception 'Course access required'; end if;
 if p_rating is null or p_rating<1 or p_rating>5 then raise exception 'Rating must be between 1 and 5'; end if;
 clean_comment:=btrim(p_comment);
 if char_length(clean_comment)<20 or char_length(clean_comment)>800 then raise exception 'Review must be between 20 and 800 characters'; end if;
 select coalesce(nullif(split_part(btrim(p.full_name),' ',1),''),'Ostento student') into display_name
 from public.profiles p where p.id=auth.uid();
 if display_name is null then raise exception 'Student profile required'; end if;
 insert into public.course_reviews(course_id,student_id,rating,comment,reviewer_name,status)
 values(p_course_id,auth.uid(),p_rating,clean_comment,left(display_name,80),'pending')
 on conflict(student_id,course_id) do update set
  rating=excluded.rating,
  comment=excluded.comment,
  reviewer_name=excluded.reviewer_name,
  status='pending',
  updated_at=now()
 returning id into review_id;
 return jsonb_build_object('id',review_id,'status','pending');
end;
$$;
create function private.moderate_course_review(p_review_id uuid,p_status text) returns jsonb language plpgsql security definer set search_path = '' as $$
begin
 if not private.is_admin() then raise exception 'Administrator access required'; end if;
 if p_status not in ('approved','rejected') then raise exception 'Invalid review status'; end if;
 update public.course_reviews set status=p_status,updated_at=now() where id=p_review_id;
 if not found then raise exception 'Review not found'; end if;
 return jsonb_build_object('id',p_review_id,'status',p_status);
end;
$$;
revoke all on function private.submit_course_review(uuid,smallint,text), private.moderate_course_review(uuid,text) from public,anon,authenticated;
grant execute on function private.submit_course_review(uuid,smallint,text), private.moderate_course_review(uuid,text) to authenticated;

-- Enrolment is granted by a narrow function, never by a client insert.
-- A paid enrolment still requires a verified payment written by the payment
-- webhook. These two paths cover free courses and administrator grants.
create function private.self_enroll(p_course_id uuid) returns jsonb language plpgsql security definer set search_path = '' as $$
declare target public.courses; enrollment_id uuid;
begin
 if auth.uid() is null or not private.verified() then raise exception 'Verified sign-in required'; end if;
 select * into target from public.courses where id=p_course_id;
 if not found or not target.is_published or not target.enrollment_open then
  raise exception 'Course is not open for enrolment'; end if;
 if target.price_minor is not null then raise exception 'This course requires payment'; end if;
 insert into public.enrollments(user_id,course_id,verified_payment_id,source,expires_at)
 values(auth.uid(),p_course_id,null,'grant',
  case when target.access_days is null then null else now()+make_interval(days=>target.access_days) end)
 on conflict(user_id,course_id) do nothing
 returning id into enrollment_id;
 if enrollment_id is null then
  -- Already enrolled, or a revoked enrolment this function must not reinstate.
  select id into enrollment_id from public.enrollments
   where user_id=auth.uid() and course_id=p_course_id and status='active';
  if enrollment_id is null then raise exception 'Course access is not available for this account'; end if;
  return jsonb_build_object('enrollment_id',enrollment_id,'created',false);
 end if;
 return jsonb_build_object('enrollment_id',enrollment_id,'created',true);
end;
$$;
create function private.grant_enrollment(p_user_id uuid,p_course_id uuid,p_expires_at timestamptz default null) returns jsonb language plpgsql security definer set search_path = '' as $$
declare enrollment_id uuid;
begin
 if not private.is_admin() then raise exception 'Administrator access required'; end if;
 if not exists(select 1 from public.profiles where id=p_user_id) then raise exception 'Student not found'; end if;
 if not exists(select 1 from public.courses where id=p_course_id) then raise exception 'Course not found'; end if;
 insert into public.enrollments(user_id,course_id,verified_payment_id,source,status,expires_at)
 values(p_user_id,p_course_id,null,'grant','active',p_expires_at)
 on conflict(user_id,course_id) do update set status='active',expires_at=excluded.expires_at
 returning id into enrollment_id;
 return jsonb_build_object('enrollment_id',enrollment_id,'course_id',p_course_id,'user_id',p_user_id);
end;
$$;
revoke all on function private.self_enroll(uuid), private.grant_enrollment(uuid,uuid,timestamptz) from public,anon,authenticated;
grant execute on function private.self_enroll(uuid), private.grant_enrollment(uuid,uuid,timestamptz) to authenticated;

-- Saving unfinished work. This never sets completed_at and never issues a
-- certificate; only complete_lesson does that, after its own access checks.
create function private.save_lesson_progress(p_lesson_id uuid,p_checklist_done boolean[],p_position_seconds integer default null) returns jsonb language plpgsql security definer set search_path = '' as $$
declare target public.lessons; checks boolean[]; finished boolean;
begin
 if auth.uid() is null or not private.verified() then raise exception 'Verified sign-in required'; end if;
 select * into target from public.lessons where id=p_lesson_id and is_published;
 if not found or not private.has_access(target.course_id) then raise exception 'Course access required'; end if;
 checks := coalesce(p_checklist_done,'{}');
 if array_length(checks,1) > 200 then raise exception 'Too many checklist items'; end if;
 finished := array_length(checks,1) is not null and not (false = any(checks));
 insert into public.lesson_progress(user_id,lesson_id,checklist_done,practice_done,position_seconds)
 values(auth.uid(),target.id,checks,finished,greatest(coalesce(p_position_seconds,0),0))
 on conflict(user_id,lesson_id) do update set
  checklist_done=excluded.checklist_done,
  practice_done=excluded.practice_done,
  position_seconds=coalesce(p_position_seconds,public.lesson_progress.position_seconds);
 return jsonb_build_object('practice_done',finished);
end;
$$;
revoke all on function private.save_lesson_progress(uuid,boolean[],integer) from public,anon,authenticated;
grant execute on function private.save_lesson_progress(uuid,boolean[],integer) to authenticated;

-- Administrator content writes.
create function private.upsert_course(p_id uuid,p_title text,p_summary text,p_price_minor bigint,p_is_published boolean,p_enrollment_open boolean) returns jsonb language plpgsql security definer set search_path = '' as $$
begin
 if not private.is_admin() then raise exception 'Administrator access required'; end if;
 update public.courses set
  title=p_title,summary=p_summary,price_minor=p_price_minor,
  is_published=p_is_published,enrollment_open=p_enrollment_open
 where id=p_id;
 if not found then raise exception 'Course not found'; end if;
 return jsonb_build_object('id',p_id);
end;
$$;
create function private.create_lesson(p_course_id uuid,p_title text,p_module_title text,p_position integer,p_body text,p_outcome text,p_practice text[],p_checklist text[],p_recall_question text,p_recall_answer text,p_tools text) returns jsonb language plpgsql security definer set search_path = '' as $$
declare lesson_id uuid;
begin
 if not private.is_admin() then raise exception 'Administrator access required'; end if;
 insert into public.lessons(course_id,title,module_title,position,body,outcome,practice,checklist,recall_question,recall_answer,tools,is_required,is_published)
 values(p_course_id,p_title,p_module_title,p_position,p_body,p_outcome,coalesce(p_practice,'{}'),coalesce(p_checklist,'{}'),p_recall_question,p_recall_answer,p_tools,true,false)
 returning id into lesson_id;
 return jsonb_build_object('id',lesson_id);
end;
$$;
create function private.publish_lesson(p_lesson_id uuid,p_is_published boolean) returns jsonb language plpgsql security definer set search_path = '' as $$
begin
 if not private.is_admin() then raise exception 'Administrator access required'; end if;
 update public.lessons set is_published=p_is_published where id=p_lesson_id;
 if not found then raise exception 'Lesson not found'; end if;
 return jsonb_build_object('id',p_lesson_id,'is_published',p_is_published);
end;
$$;
revoke all on function private.upsert_course(uuid,text,text,bigint,boolean,boolean), private.create_lesson(uuid,text,text,integer,text,text,text[],text[],text,text,text), private.publish_lesson(uuid,boolean) from public,anon,authenticated;
grant execute on function private.upsert_course(uuid,text,text,bigint,boolean,boolean), private.create_lesson(uuid,text,text,integer,text,text,text[],text[],text,text,text), private.publish_lesson(uuid,boolean) to authenticated;

-- Video playback. The access check runs here rather than in the application,
-- so the provider reference is only reachable once the same enrolment rules
-- that guard the lesson itself have passed. The caller signs a short-lived
-- playback token from what this returns; it never receives a URL.
create function private.lesson_playback(p_lesson_id uuid) returns jsonb language plpgsql security definer set search_path = '' as $$
declare target public.lessons; asset private.video_assets;
begin
 if auth.uid() is null or not private.verified() then raise exception 'Verified sign-in required'; end if;
 select * into target from public.lessons where id=p_lesson_id and is_published;
 if not found or not private.has_access(target.course_id) then raise exception 'Course access required'; end if;
 if target.video_asset_id is null then raise exception 'This lesson has no video'; end if;
 select * into asset from private.video_assets where id=target.video_asset_id;
 if not found then raise exception 'This lesson has no video'; end if;
 return jsonb_build_object('provider',asset.provider,'provider_asset_id',asset.provider_asset_id,'protection',asset.protection,'ready',asset.ready);
end;
$$;
revoke all on function private.lesson_playback(uuid) from public,anon,authenticated;
grant execute on function private.lesson_playback(uuid) to authenticated;

-- Written by the provider webhook with the secret key, never by a browser.
create function private.record_video_asset(p_lesson_id uuid,p_provider text,p_provider_asset_id text,p_protection text,p_ready boolean) returns jsonb language plpgsql security definer set search_path = '' as $$
declare asset_id uuid;
begin
 insert into private.video_assets(provider,provider_asset_id,protection,ready)
 values(p_provider,p_provider_asset_id,p_protection,coalesce(p_ready,false))
 on conflict(provider,provider_asset_id) do update set
  ready=excluded.ready,protection=excluded.protection
 returning id into asset_id;
 if p_lesson_id is not null then
  update public.lessons set video_asset_id=asset_id where id=p_lesson_id;
  if not found then raise exception 'Lesson not found'; end if;
 end if;
 return jsonb_build_object('video_asset_id',asset_id,'ready',coalesce(p_ready,false));
end;
$$;
revoke all on function private.record_video_asset(uuid,text,text,text,boolean) from public,anon,authenticated;
grant execute on function private.record_video_asset(uuid,text,text,text,boolean) to service_role;

-- Auth owns this trigger. Metadata supplies contact details, never privileges.
create function private.create_student_profile() returns trigger language plpgsql security definer set search_path = '' as $$
declare student_sequence bigint;
begin
 if new.email_confirmed_at is not null and not coalesce(new.is_anonymous,false) then
  if exists(select 1 from public.profiles where id=new.id) then return new; end if;
  student_sequence := nextval('private.student_number_seq');
  insert into public.profiles(id,full_name,phone,student_number)
  values(new.id,coalesce(nullif(left(trim(new.raw_user_meta_data->>'full_name'),120),''),'Student'),
  left(coalesce(new.raw_user_meta_data->>'phone',''),22),
  'OA-'||to_char(now(),'YYYY')||'-'||lpad(student_sequence::text,greatest(7,length(student_sequence::text)),'0'))
  on conflict(id) do nothing;
 end if;
 return new;
end;
$$;
revoke all on function private.create_student_profile() from public,anon,authenticated;
create trigger academy_student_profile after insert or update of email_confirmed_at on auth.users
 for each row execute function private.create_student_profile();

alter table public.profiles enable row level security;
alter table public.courses enable row level security;
alter table public.lessons enable row level security;
alter table public.orders enable row level security;
alter table public.enrollments enable row level security;
alter table public.lesson_progress enable row level security;
alter table public.certificates enable row level security;
alter table public.course_reviews enable row level security;
alter table private.video_assets enable row level security;
alter table private.verified_payments enable row level security;
alter table private.rate_limits enable row level security;
revoke all on public.profiles,public.courses,public.lessons,public.orders,public.enrollments,public.lesson_progress,public.certificates,public.course_reviews from anon,authenticated;
grant select on public.courses to anon,authenticated;
grant select on public.profiles,public.lessons,public.orders,public.enrollments,public.lesson_progress,public.certificates to authenticated;
grant select on public.course_reviews to anon,authenticated;
grant update(full_name,phone) on public.profiles to authenticated;
-- No table-level insert or update for authenticated. Administrator writes go
-- through the definer functions below, so a policy mistake cannot expose them.
grant all on public.profiles,public.courses,public.lessons,public.orders,public.enrollments,public.lesson_progress,public.certificates,public.course_reviews to service_role;
grant usage on schema private to service_role;
grant all on private.video_assets,private.verified_payments,private.rate_limits to service_role;
create policy video_assets_no_direct_access on private.video_assets for all to anon,authenticated using(false) with check(false);
create policy verified_payments_no_direct_access on private.verified_payments for all to anon,authenticated using(false) with check(false);
create policy rate_limits_no_direct_access on private.rate_limits for all to anon,authenticated using(false) with check(false);
create policy course_public on public.courses for select to anon using(is_published);
create policy course_authenticated_read on public.courses for select to authenticated using(is_published or (select private.is_admin()));
create policy course_admin_insert on public.courses for insert to authenticated with check((select private.is_admin()));
create policy course_admin_update on public.courses for update to authenticated using((select private.is_admin())) with check((select private.is_admin()));
create policy profile_owner_read on public.profiles for select to authenticated using(id=(select auth.uid()) and (select private.verified()));
create policy profile_owner_update on public.profiles for update to authenticated using(id=(select auth.uid()) and (select private.verified())) with check(id=(select auth.uid()) and (select private.verified()));
create policy lesson_access on public.lessons for select to authenticated using((is_published and private.has_access(course_id)) or (select private.is_admin()));
create policy lesson_admin_insert on public.lessons for insert to authenticated with check((select private.is_admin()));
create policy lesson_admin_update on public.lessons for update to authenticated using((select private.is_admin())) with check((select private.is_admin()));
create policy order_owner on public.orders for select to authenticated using(user_id=(select auth.uid()) and (select private.verified()));
create policy enrollment_owner on public.enrollments for select to authenticated using(user_id=(select auth.uid()) and (select private.verified()));
create policy progress_owner on public.lesson_progress for select to authenticated using(user_id=(select auth.uid()) and (select private.verified()));
create policy certificate_owner on public.certificates for select to authenticated using(user_id=(select auth.uid()) and (select private.verified()));
create policy course_review_public on public.course_reviews for select to anon using(status='approved');
create policy course_review_authenticated on public.course_reviews for select to authenticated using(
 status='approved'
 or (student_id=(select auth.uid()) and (select private.verified()))
 or (select private.is_admin())
);

-- A narrow, authenticated transaction owns completion and certificate issuance.
create function private.complete_lesson(p_lesson_id uuid) returns jsonb language plpgsql security definer set search_path = '' as $$
declare target public.lessons; student public.profiles; required_count integer; remaining integer; cert uuid;
begin
 if auth.uid() is null or not private.verified() then raise exception 'Verified sign-in required'; end if;
 select * into target from public.lessons where id=p_lesson_id and is_published;
 if not found or not private.has_access(target.course_id) then raise exception 'Course access required'; end if;
 -- Serialize completions for this enrolment, including concurrent final lessons.
 perform 1 from public.enrollments where user_id=auth.uid() and course_id=target.course_id for update;
 if not private.has_access(target.course_id) then raise exception 'Course access expired'; end if;
 insert into public.lesson_progress(user_id,lesson_id,completed_at,practice_done)
 values(auth.uid(),target.id,now(),true)
 on conflict(user_id,lesson_id) do update set completed_at=coalesce(public.lesson_progress.completed_at,excluded.completed_at),practice_done=true;
 select count(*),count(*) filter(where p.completed_at is null)
 into required_count,remaining from public.lessons l
 left join public.lesson_progress p on p.lesson_id=l.id and p.user_id=auth.uid()
 where l.course_id=target.course_id and l.is_required and l.is_published;
 if required_count>0 and remaining=0 then
  select * into student from public.profiles where id=auth.uid();
  insert into public.certificates(user_id,course_id,student_name,student_number,course_title)
  select student.id,target.course_id,student.full_name,student.student_number,c.title from public.courses c where c.id=target.course_id
  on conflict(user_id,course_id) do nothing;
  select id into cert from public.certificates where user_id=auth.uid() and course_id=target.course_id and revoked_at is null;
 end if;
 return jsonb_build_object('completed',true,'certificate_id',cert);
end;
$$;
revoke all on function private.complete_lesson(uuid) from public,anon,authenticated;
grant execute on function private.complete_lesson(uuid) to authenticated;
create function public.complete_lesson(p_lesson_id uuid) returns jsonb language sql security invoker set search_path = '' as $$
 select private.complete_lesson(p_lesson_id);
$$;
revoke all on function public.complete_lesson(uuid) from public,anon,authenticated;
grant execute on function public.complete_lesson(uuid) to authenticated;
create function public.submit_course_review(p_course_id uuid,p_rating smallint,p_comment text) returns jsonb language sql security invoker set search_path = '' as $$
 select private.submit_course_review(p_course_id,p_rating,p_comment);
$$;
revoke all on function public.submit_course_review(uuid,smallint,text) from public,anon,authenticated;
grant execute on function public.submit_course_review(uuid,smallint,text) to authenticated;
create function public.moderate_course_review(p_review_id uuid,p_status text) returns jsonb language sql security invoker set search_path = '' as $$
 select private.moderate_course_review(p_review_id,p_status);
$$;
revoke all on function public.moderate_course_review(uuid,text) from public,anon,authenticated;
grant execute on function public.moderate_course_review(uuid,text) to authenticated;
create function public.self_enroll(p_course_id uuid) returns jsonb language sql security invoker set search_path = '' as $$
 select private.self_enroll(p_course_id);
$$;
revoke all on function public.self_enroll(uuid) from public,anon,authenticated;
grant execute on function public.self_enroll(uuid) to authenticated;
create function public.grant_enrollment(p_user_id uuid,p_course_id uuid,p_expires_at timestamptz default null) returns jsonb language sql security invoker set search_path = '' as $$
 select private.grant_enrollment(p_user_id,p_course_id,p_expires_at);
$$;
revoke all on function public.grant_enrollment(uuid,uuid,timestamptz) from public,anon,authenticated;
grant execute on function public.grant_enrollment(uuid,uuid,timestamptz) to authenticated;
create function public.save_lesson_progress(p_lesson_id uuid,p_checklist_done boolean[],p_position_seconds integer default null) returns jsonb language sql security invoker set search_path = '' as $$
 select private.save_lesson_progress(p_lesson_id,p_checklist_done,p_position_seconds);
$$;
revoke all on function public.save_lesson_progress(uuid,boolean[],integer) from public,anon,authenticated;
grant execute on function public.save_lesson_progress(uuid,boolean[],integer) to authenticated;
create function public.upsert_course(p_id uuid,p_title text,p_summary text,p_price_minor bigint,p_is_published boolean,p_enrollment_open boolean) returns jsonb language sql security invoker set search_path = '' as $$
 select private.upsert_course(p_id,p_title,p_summary,p_price_minor,p_is_published,p_enrollment_open);
$$;
revoke all on function public.upsert_course(uuid,text,text,bigint,boolean,boolean) from public,anon,authenticated;
grant execute on function public.upsert_course(uuid,text,text,bigint,boolean,boolean) to authenticated;
create function public.create_lesson(p_course_id uuid,p_title text,p_module_title text,p_position integer,p_body text,p_outcome text,p_practice text[],p_checklist text[],p_recall_question text,p_recall_answer text,p_tools text) returns jsonb language sql security invoker set search_path = '' as $$
 select private.create_lesson(p_course_id,p_title,p_module_title,p_position,p_body,p_outcome,p_practice,p_checklist,p_recall_question,p_recall_answer,p_tools);
$$;
revoke all on function public.create_lesson(uuid,text,text,integer,text,text,text[],text[],text,text,text) from public,anon,authenticated;
grant execute on function public.create_lesson(uuid,text,text,integer,text,text,text[],text[],text,text,text) to authenticated;
create function public.publish_lesson(p_lesson_id uuid,p_is_published boolean) returns jsonb language sql security invoker set search_path = '' as $$
 select private.publish_lesson(p_lesson_id,p_is_published);
$$;
revoke all on function public.publish_lesson(uuid,boolean) from public,anon,authenticated;
grant execute on function public.publish_lesson(uuid,boolean) to authenticated;
create function public.lesson_playback(p_lesson_id uuid) returns jsonb language sql security invoker set search_path = '' as $$
 select private.lesson_playback(p_lesson_id);
$$;
revoke all on function public.lesson_playback(uuid) from public,anon,authenticated;
grant execute on function public.lesson_playback(uuid) to authenticated;
create function public.record_video_asset(p_lesson_id uuid,p_provider text,p_provider_asset_id text,p_protection text,p_ready boolean) returns jsonb language sql security invoker set search_path = '' as $$
 select private.record_video_asset(p_lesson_id,p_provider,p_provider_asset_id,p_protection,p_ready);
$$;
revoke all on function public.record_video_asset(uuid,text,text,text,boolean) from public,anon,authenticated;
grant execute on function public.record_video_asset(uuid,text,text,text,boolean) to service_role;
-- Returns true while the bucket is under its limit for the current window.
create function private.consume_rate_limit(p_bucket text,p_limit integer,p_window_seconds integer) returns boolean language plpgsql security definer set search_path = '' as $$
declare used integer;
begin
 -- Occasional sweep instead of one on every call.
 if random() < 0.01 then
  delete from private.rate_limits where window_start < now() - interval '1 day';
 end if;
 insert into private.rate_limits(bucket,attempts,window_start) values(left(p_bucket,200),1,now())
 on conflict(bucket) do update set
  attempts = case when private.rate_limits.window_start < now() - make_interval(secs=>p_window_seconds)
   then 1 else private.rate_limits.attempts + 1 end,
  window_start = case when private.rate_limits.window_start < now() - make_interval(secs=>p_window_seconds)
   then now() else private.rate_limits.window_start end
 returning attempts into used;
 return used <= p_limit;
end;
$$;
create function public.consume_rate_limit(p_bucket text,p_limit integer,p_window_seconds integer) returns boolean language sql security invoker set search_path = '' as $$
 select private.consume_rate_limit(p_bucket,p_limit,p_window_seconds);
$$;
revoke all on function private.consume_rate_limit(text,integer,integer), public.consume_rate_limit(text,integer,integer) from public,anon,authenticated;
grant execute on function private.consume_rate_limit(text,integer,integer), public.consume_rate_limit(text,integer,integer) to service_role;
commit;
