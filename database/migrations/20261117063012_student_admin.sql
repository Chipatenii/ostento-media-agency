-- Ostento Academy: finding students and managing their access from the
-- admin console. Administrators could already grant a course with
-- grant_enrollment(user_id, ...), but had no way to find a student's id,
-- because profiles are readable only by their owner. This adds:
--
--   * private.find_students(query): look a student up by email address,
--     student number or part of their name, with their current access.
--   * private.revoke_enrollment(user_id, course_id): end a student's access.
--     Progress and certificates already earned are kept.
--
-- Same pattern as the baseline: administrator checks inside SECURITY
-- DEFINER functions, thin public wrappers, no table grant changes.
begin;

create function private.find_students(p_query text) returns setof jsonb
language plpgsql stable security definer set search_path = '' as $$
declare q text := btrim(coalesce(p_query, ''));
begin
 if not private.is_admin() then raise exception 'Administrator access required'; end if;
 if char_length(q) < 3 then raise exception 'Enter at least 3 characters'; end if;
 return query
 select jsonb_build_object(
  'id', p.id, 'full_name', p.full_name, 'student_number', p.student_number, 'email', u.email,
  'role', p.role, 'created_at', p.created_at,
  'enrollments', coalesce((
   select jsonb_agg(jsonb_build_object('course_id', e.course_id, 'status', e.status, 'source', e.source,
     'expires_at', e.expires_at) order by e.created_at)
   from public.enrollments e where e.user_id = p.id), '[]'::jsonb))
 from public.profiles p join auth.users u on u.id = p.id
 where lower(u.email) = lower(q)
  or upper(p.student_number) = upper(q)
  or p.full_name ilike '%' || replace(replace(replace(q, '\', '\\'), '%', '\%'), '_', '\_') || '%'
 order by p.full_name
 limit 20;
end;
$$;

create function private.revoke_enrollment(p_user_id uuid, p_course_id uuid) returns jsonb
language plpgsql security definer set search_path = '' as $$
begin
 if not private.is_admin() then raise exception 'Administrator access required'; end if;
 update public.enrollments set status = 'revoked' where user_id = p_user_id and course_id = p_course_id and status = 'active';
 if not found then raise exception 'This student has no active enrolment in that course'; end if;
 return jsonb_build_object('user_id', p_user_id, 'course_id', p_course_id, 'status', 'revoked');
end;
$$;

revoke all on function private.find_students(text), private.revoke_enrollment(uuid, uuid) from public, anon, authenticated;
grant execute on function private.find_students(text), private.revoke_enrollment(uuid, uuid) to authenticated;

create function public.find_students(p_query text) returns setof jsonb language sql stable security invoker set search_path = '' as $$
 select * from private.find_students(p_query);
$$;
create function public.revoke_enrollment(p_user_id uuid, p_course_id uuid) returns jsonb language sql security invoker set search_path = '' as $$
 select private.revoke_enrollment(p_user_id, p_course_id);
$$;
revoke all on function public.find_students(text), public.revoke_enrollment(uuid, uuid) from public, anon, authenticated;
grant execute on function public.find_students(text), public.revoke_enrollment(uuid, uuid) to authenticated;

commit;
