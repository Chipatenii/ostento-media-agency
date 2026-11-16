-- Additive change for the existing academy baseline. Never replay schema.sql on production.
begin;
alter table public.orders add column access_days integer check(access_days > 0);

create table public.subscription_plans (
 id uuid primary key default gen_random_uuid(), slug text not null unique check(slug ~ '^[a-z0-9-]+$'),
 name text not null check(char_length(name) between 2 and 100), description text not null default '',
 features text[] not null default '{}', is_active boolean not null default false,
 grace_days integer not null default 0 check(grace_days between 0 and 30),
 sort_order integer not null default 0, created_at timestamptz not null default now(), updated_at timestamptz not null default now()
);
create table public.plan_prices (
 id uuid primary key default gen_random_uuid(), plan_id uuid not null references public.subscription_plans(id),
 price_minor bigint not null check(price_minor between 1 and 1000000000), currency text not null default 'ZMW' check(currency='ZMW'),
 interval_unit text not null check(interval_unit in ('month','year')), interval_count integer not null check(interval_count between 1 and 12),
 is_active boolean not null default false, created_at timestamptz not null default now(),
 unique(id,plan_id)
);
create table public.subscription_plan_courses (
 plan_id uuid not null references public.subscription_plans(id), course_id uuid not null references public.courses(id),
 primary key(plan_id,course_id)
);
create table public.subscriptions (
 id uuid primary key default gen_random_uuid(), user_id uuid not null references public.profiles(id),
 plan_id uuid not null references public.subscription_plans(id), plan_price_id uuid not null,
 status text not null default 'pending' check(status in ('pending','active','past_due','cancelled','expired')),
 current_period_start timestamptz, current_period_end timestamptz, grace_ends_at timestamptz,
 cancel_at_period_end boolean not null default false, cancelled_at timestamptz,
 created_at timestamptz not null default now(), updated_at timestamptz not null default now(),
 foreign key(plan_price_id,plan_id) references public.plan_prices(id,plan_id),
 check((current_period_start is null)=(current_period_end is null)),
 check(current_period_end>current_period_start)
);
create unique index subscription_one_live on public.subscriptions(user_id) where status in ('pending','active','past_due');
create index subscription_user_idx on public.subscriptions(user_id,current_period_end);
create index subscription_price_idx on public.subscriptions(plan_price_id,plan_id);
create index subscription_plan_idx on public.subscriptions(plan_id);
create index plan_prices_plan_idx on public.plan_prices(plan_id);
create index plan_courses_course_idx on public.subscription_plan_courses(course_id);
create table public.subscription_invoices (
 id uuid primary key default gen_random_uuid(), subscription_id uuid not null references public.subscriptions(id),
 period_start timestamptz not null, period_end timestamptz not null check(period_end>period_start),
 amount_minor bigint not null check(amount_minor between 1 and 1000000000), currency text not null check(currency='ZMW'),
 status text not null default 'open' check(status in ('open','pending','paid','failed','void')),
 due_at timestamptz not null, paid_at timestamptz, created_at timestamptz not null default now(),
 unique(subscription_id,period_start)
);
create unique index invoice_one_unpaid on public.subscription_invoices(subscription_id) where status in ('open','pending','failed');

-- Attempt payloads and provider events are never exposed as public tables.
create table private.course_payment_attempts (
 id uuid primary key default gen_random_uuid(), user_id uuid not null references public.profiles(id),
 order_id uuid not null references public.orders(id), provider text not null default 'lipila' check(provider='lipila'),
 environment text not null check(environment in ('sandbox','production')),
 merchant_reference uuid not null unique default gen_random_uuid(), provider_identifier text,
 provider_external_id text, payment_method text not null check(payment_method in ('mobile_money','card')),
 status text not null default 'pending' check(status in ('pending','successful','failed')),
 amount_minor bigint not null check(amount_minor>0), currency text not null check(currency='ZMW'),
 redirect_url text, created_at timestamptz not null default now(), updated_at timestamptz not null default now()
);
create unique index course_attempt_live on private.course_payment_attempts(order_id) where status='pending';
create index course_attempt_user_idx on private.course_payment_attempts(user_id);
create index course_attempt_order_idx on private.course_payment_attempts(order_id);
create unique index course_attempt_provider_idx on private.course_payment_attempts(environment,provider_identifier) where provider_identifier is not null;
create table private.subscription_payment_attempts (
 id uuid primary key default gen_random_uuid(), user_id uuid not null references public.profiles(id),
 invoice_id uuid not null references public.subscription_invoices(id), provider text not null default 'lipila' check(provider='lipila'),
 environment text not null check(environment in ('sandbox','production')),
 merchant_reference uuid not null unique default gen_random_uuid(), provider_identifier text,
 provider_external_id text, payment_method text not null check(payment_method in ('mobile_money','card')),
 status text not null default 'pending' check(status in ('pending','successful','failed')),
 amount_minor bigint not null check(amount_minor>0), currency text not null check(currency='ZMW'),
 redirect_url text, created_at timestamptz not null default now(), updated_at timestamptz not null default now()
);
create unique index subscription_attempt_live on private.subscription_payment_attempts(invoice_id) where status='pending';
create index subscription_attempt_user_idx on private.subscription_payment_attempts(user_id);
create index subscription_attempt_invoice_idx on private.subscription_payment_attempts(invoice_id);
create unique index subscription_attempt_provider_idx on private.subscription_payment_attempts(environment,provider_identifier) where provider_identifier is not null;
create table private.payment_provider_events (
 id uuid primary key default gen_random_uuid(), provider text not null default 'lipila', environment text not null,
 provider_event_id text not null, merchant_reference text, event_type text not null,
 processing_status text not null default 'received' check(processing_status in ('received','processed','ignored')),
 payload jsonb not null, received_at timestamptz not null default now(), processed_at timestamptz,
 unique(provider,environment,provider_event_id)
);

do $$ declare n text; begin
 foreach n in array array['subscription_plans','plan_prices','subscription_plan_courses','subscriptions','subscription_invoices'] loop
  execute format('alter table public.%I enable row level security',n);
  execute format('revoke all on public.%I from anon,authenticated',n);
  execute format('grant select on public.%I to authenticated',n);
  execute format('grant all on public.%I to service_role',n);
 end loop;
 foreach n in array array['course_payment_attempts','subscription_payment_attempts','payment_provider_events'] loop
  execute format('alter table private.%I enable row level security',n);
  execute format('revoke all on private.%I from anon,authenticated',n);
  execute format('grant all on private.%I to service_role',n);
  execute format('create policy no_browser_access on private.%I for all to anon,authenticated using(false) with check(false)',n);
 end loop;
end $$;
grant select on public.subscription_plans,public.plan_prices,public.subscription_plan_courses to anon;
create policy plans_anon on public.subscription_plans for select to anon using(is_active);
create policy plans_auth on public.subscription_plans for select to authenticated using(is_active or (select private.is_admin()) or exists(select 1 from public.subscriptions s where s.plan_id=subscription_plans.id and s.user_id=(select auth.uid())));
create policy prices_anon on public.plan_prices for select to anon using(is_active and exists(select 1 from public.subscription_plans p where p.id=plan_id and p.is_active));
create policy prices_auth on public.plan_prices for select to authenticated using((is_active and exists(select 1 from public.subscription_plans p where p.id=plan_id and p.is_active)) or (select private.is_admin()) or exists(select 1 from public.subscriptions s where s.plan_price_id=plan_prices.id and s.user_id=(select auth.uid())));
create policy mapping_anon on public.subscription_plan_courses for select to anon using(exists(select 1 from public.subscription_plans p where p.id=plan_id and p.is_active));
create policy mapping_auth on public.subscription_plan_courses for select to authenticated using(exists(select 1 from public.subscription_plans p where p.id=plan_id and p.is_active) or (select private.is_admin()));
create policy subscriptions_owner on public.subscriptions for select to authenticated using((user_id=(select auth.uid()) and (select private.verified())) or (select private.is_admin()));
create policy invoices_owner on public.subscription_invoices for select to authenticated using(exists(select 1 from public.subscriptions s where s.id=subscription_id and s.user_id=(select auth.uid()) and (select private.verified())) or (select private.is_admin()));

create or replace function private.has_access(p_course_id uuid) returns boolean language sql stable security definer set search_path='' as $$
 select auth.uid() is not null and private.verified() and (
 exists(select 1 from public.enrollments e where e.user_id=auth.uid() and e.course_id=p_course_id and e.status='active' and (e.expires_at is null or e.expires_at>now()))
 or exists(select 1 from public.subscriptions s join public.subscription_plan_courses pc on pc.plan_id=s.plan_id
 where s.user_id=auth.uid() and pc.course_id=p_course_id and s.current_period_start<=now()
 and ((s.status in ('active','cancelled') and s.current_period_end>now())
 or (s.status in ('active','past_due') and not s.cancel_at_period_end and s.grace_ends_at>now()))));
$$;
create function private.effective_course_access() returns table(course_id uuid,access_source text,expires_at timestamptz,plan_id uuid) language sql stable security definer set search_path='' as $$
 select distinct on (x.course_id) x.course_id,x.access_source,x.expires_at,x.plan_id from (
 select e.course_id,case when e.source='payment' then 'purchase' else 'grant' end access_source,e.expires_at,null::uuid plan_id,0 priority
 from public.enrollments e where e.user_id=auth.uid() and e.status='active' and (e.expires_at is null or e.expires_at>now())
 union all
 select pc.course_id,'subscription',case when not s.cancel_at_period_end then greatest(s.grace_ends_at,s.current_period_end) else s.current_period_end end,s.plan_id,1
 from public.subscriptions s join public.subscription_plan_courses pc on pc.plan_id=s.plan_id
 where s.user_id=auth.uid() and s.current_period_start<=now() and ((s.status in ('active','cancelled') and s.current_period_end>now()) or (s.status in ('active','past_due') and not s.cancel_at_period_end and s.grace_ends_at>now()))
 ) x where private.verified() order by x.course_id,x.priority,x.expires_at desc nulls first;
$$;
create function public.effective_course_access() returns table(course_id uuid,access_source text,expires_at timestamptz,plan_id uuid) language sql security invoker set search_path='' as $$ select * from private.effective_course_access(); $$;

create function private.payment_attempt(p_id uuid) returns jsonb language sql stable security definer set search_path='' as $$
 select to_jsonb(a) from private.course_payment_attempts a where a.id=p_id
 union all select to_jsonb(a) from private.subscription_payment_attempts a where a.id=p_id;
$$;
create function private.prepare_course_payment(p_course_id uuid,p_method text,p_environment text,p_expected_amount bigint) returns jsonb language plpgsql security definer set search_path='' as $$
declare c public.courses; o public.orders; a private.course_payment_attempts;
begin
 if not private.verified() then raise exception 'Verified sign-in required'; end if;
 perform pg_advisory_xact_lock(hashtextextended(auth.uid()::text,0));
 select * into c from public.courses where id=p_course_id for share;
 if not found or not c.is_published or not c.enrollment_open or c.price_minor is null or c.currency<>'ZMW' then raise exception 'Course is not available to purchase'; end if;
 if private.has_access(c.id) then raise exception 'You already have course access'; end if;
 if exists(select 1 from public.enrollments where user_id=auth.uid() and course_id=c.id and status='revoked') then raise exception 'Contact support about this course'; end if;
 select * into o from public.orders where user_id=auth.uid() and course_id=c.id and status='pending' order by created_at desc limit 1 for update;
 if not found then
  insert into public.orders(user_id,course_id,amount_minor,currency,access_days) values(auth.uid(),c.id,c.price_minor,c.currency,c.access_days) returning * into o;
 end if;
 if o.amount_minor is distinct from p_expected_amount then raise exception 'The price changed. Refresh checkout before paying'; end if;
 select * into a from private.course_payment_attempts where order_id=o.id and status='pending';
 if found then
  if a.environment<>p_environment then raise exception 'Pending payment belongs to another environment'; end if;
  return to_jsonb(a)||jsonb_build_object('created',false);
 end if;
 insert into private.course_payment_attempts(user_id,order_id,environment,payment_method,amount_minor,currency)
 values(auth.uid(),o.id,p_environment,p_method,o.amount_minor,o.currency) returning * into a;
 return to_jsonb(a)||jsonb_build_object('created',true);
end; $$;

create function private.prepare_membership_invoice(p_price_id uuid) returns uuid language plpgsql security definer set search_path='' as $$
declare price public.plan_prices; s public.subscriptions; inv public.subscription_invoices; start_at timestamptz;
begin
 if not private.verified() then raise exception 'Verified sign-in required'; end if;
 perform pg_advisory_xact_lock(hashtextextended(auth.uid()::text,0));
 select * into s from public.subscriptions where user_id=auth.uid() and status in ('pending','active','past_due') for update;
 if found and s.plan_price_id<>p_price_id then raise exception 'Contact support to change an existing membership'; end if;
 if s.id is null then
  select * into s from public.subscriptions where user_id=auth.uid() and plan_price_id=p_price_id order by created_at desc limit 1 for update;
 end if;
 select * into price from public.plan_prices where id=p_price_id;
 if not found then raise exception 'Plan unavailable'; end if;
 if s.id is null then
  if not price.is_active or not exists(select 1 from public.subscription_plans where id=price.plan_id and is_active) then raise exception 'Plan unavailable'; end if;
  if exists(select 1 from private.subscription_payment_attempts where user_id=auth.uid() and status='pending') then raise exception 'Resolve your pending membership payment first'; end if;
  insert into public.subscriptions(user_id,plan_id,plan_price_id) values(auth.uid(),price.plan_id,price.id) returning * into s;
 end if;
 if s.cancel_at_period_end then raise exception 'Resume membership before renewing'; end if;
 if s.current_period_end>now() then raise exception 'Your renewal is not due yet'; end if;
 select * into inv from public.subscription_invoices where subscription_id=s.id and status in ('open','pending','failed') for update;
 if found then return inv.id; end if;
 start_at:=greatest(coalesce(s.current_period_end,now()),now());
 insert into public.subscription_invoices(subscription_id,period_start,period_end,amount_minor,currency,due_at)
 values(s.id,start_at,start_at+make_interval(months=>price.interval_count*case when price.interval_unit='year' then 12 else 1 end),price.price_minor,price.currency,start_at) returning * into inv;
 return inv.id;
end; $$;
create function private.prepare_membership_payment(p_price_id uuid,p_method text,p_environment text,p_expected_amount bigint) returns jsonb language plpgsql security definer set search_path='' as $$
declare inv public.subscription_invoices; a private.subscription_payment_attempts; invoice_id uuid;
begin
 invoice_id:=private.prepare_membership_invoice(p_price_id);
 select * into inv from public.subscription_invoices where id=invoice_id for update;
 if inv.amount_minor is distinct from p_expected_amount then raise exception 'The price changed. Refresh billing before paying'; end if;
 select * into a from private.subscription_payment_attempts where subscription_payment_attempts.invoice_id=inv.id and status='pending';
 if found then
  if a.environment<>p_environment then raise exception 'Pending payment belongs to another environment'; end if;
  return to_jsonb(a)||jsonb_build_object('created',false);
 end if;
 insert into private.subscription_payment_attempts(user_id,invoice_id,environment,payment_method,amount_minor,currency)
 values(auth.uid(),inv.id,p_environment,p_method,inv.amount_minor,inv.currency) returning * into a;
 update public.subscription_invoices set status='pending' where id=inv.id;
 return to_jsonb(a)||jsonb_build_object('created',true);
end; $$;

-- This entry point is service-only. Initial collection responses cannot call settlement.
create function private.bind_payment(p_id uuid,p_identifier text,p_redirect text) returns void language plpgsql security definer set search_path='' as $$
declare a jsonb; tbl text; n integer;
begin
 a:=private.payment_attempt(p_id); if a is null then raise exception 'Payment not found'; end if;
 perform pg_advisory_xact_lock(hashtextextended(a->>'user_id',0));
 tbl:=case when a ? 'order_id' then 'course_payment_attempts' else 'subscription_payment_attempts' end;
 if p_identifier is null or length(p_identifier)<1 then raise exception 'Provider identifier required'; end if;
 perform pg_advisory_xact_lock(hashtextextended((a->>'environment')||':'||p_identifier,1));
 if exists(select 1 from private.course_payment_attempts where environment=a->>'environment' and provider_identifier=p_identifier and id<>p_id)
 or exists(select 1 from private.subscription_payment_attempts where environment=a->>'environment' and provider_identifier=p_identifier and id<>p_id) then raise exception 'Provider identity already used'; end if;
 execute format('update private.%I set provider_identifier=$2,redirect_url=$3,updated_at=now() where id=$1 and (provider_identifier is null or provider_identifier=$2)',tbl) using p_id,p_identifier,p_redirect;
 get diagnostics n=row_count;
 if n=0 then raise exception 'Provider identity changed'; end if;
end; $$;

create function private.settle_payment(p_id uuid,p_event_id text,p_environment text,p_reference uuid,p_identifier text,p_external_id text,p_status text,p_amount bigint,p_currency text,p_type text) returns jsonb language plpgsql security definer set search_path='' as $$
declare a jsonb; tbl text; o public.orders; inv public.subscription_invoices; s public.subscriptions; price public.plan_prices; payment_id uuid; n integer; end_at timestamptz;
begin
 a:=private.payment_attempt(p_id); if a is null then raise exception 'Unknown payment'; end if;
 perform pg_advisory_xact_lock(hashtextextended(a->>'user_id',0));
 tbl:=case when a ? 'order_id' then 'course_payment_attempts' else 'subscription_payment_attempts' end;
 execute format('select to_jsonb(a) from private.%I a where id=$1 for update',tbl) into a using p_id;
 if p_reference is distinct from (a->>'merchant_reference')::uuid or p_environment is distinct from a->>'environment'
 or p_amount is distinct from (a->>'amount_minor')::bigint or p_currency is distinct from a->>'currency' or p_type is distinct from 'Collection'
 or p_identifier is null or length(p_identifier)=0 or ((a->>'provider_identifier') is not null and p_identifier is distinct from a->>'provider_identifier')
 or p_status is null or p_status not in ('Pending','Successful','Failed') then raise exception 'Payment evidence mismatch'; end if;
 if p_event_id is null or length(p_event_id)=0 then raise exception 'Event reference required'; end if;
 if exists(select 1 from private.payment_provider_events where environment=p_environment and provider_event_id=p_event_id and merchant_reference<>p_reference::text) then raise exception 'Event already belongs to another payment'; end if;
 perform private.bind_payment(p_id,p_identifier,a->>'redirect_url');
 insert into private.payment_provider_events(environment,provider_event_id,merchant_reference,event_type,payload)
 values(p_environment,p_event_id,p_reference::text,p_status,jsonb_build_object('amount_minor',p_amount,'currency',p_currency,'identifier',p_identifier,'type',p_type)) on conflict do nothing;
 get diagnostics n=row_count;
 if n=0 then return jsonb_build_object('status',a->>'status'); end if;
 if a->>'status'='successful' then
  update private.payment_provider_events set processing_status='ignored',processed_at=now() where environment=p_environment and provider_event_id=p_event_id;
  return jsonb_build_object('status',a->>'status');
 end if;
 if p_status='Pending' or a->>'status'='failed' then
  update private.payment_provider_events set processing_status='ignored',processed_at=now() where environment=p_environment and provider_event_id=p_event_id;
  return jsonb_build_object('status',a->>'status');
 end if;
 if a ? 'order_id' then
  select * into o from public.orders where id=(a->>'order_id')::uuid for update;
  if o.user_id is distinct from (a->>'user_id')::uuid or o.amount_minor<>p_amount or o.currency<>p_currency or o.status<>'pending' then raise exception 'Order evidence mismatch'; end if;
  if p_status='Successful' then
   if exists(select 1 from public.enrollments where user_id=o.user_id and course_id=o.course_id and status='revoked') then raise exception 'Enrolment revoked; support review required'; end if;
   insert into private.verified_payments(order_id,user_id,course_id,amount_minor,currency,provider,provider_reference)
   values(o.id,o.user_id,o.course_id,o.amount_minor,o.currency,'lipila',p_environment||':'||p_identifier) returning id into payment_id;
   insert into public.enrollments(user_id,course_id,verified_payment_id,source,expires_at)
   values(o.user_id,o.course_id,payment_id,'payment',case when o.access_days is null then null else now()+make_interval(days=>o.access_days) end)
   on conflict(user_id,course_id) do update set verified_payment_id=excluded.verified_payment_id,source='payment',status='active',expires_at=case when public.enrollments.expires_at is null or excluded.expires_at is null then null else greatest(public.enrollments.expires_at,excluded.expires_at) end;
   update public.orders set status='paid' where id=o.id;
  end if;
 else
  select * into inv from public.subscription_invoices where id=(a->>'invoice_id')::uuid for update;
  select * into s from public.subscriptions where id=inv.subscription_id for update;
  if s.user_id is distinct from (a->>'user_id')::uuid or inv.amount_minor<>p_amount or inv.currency<>p_currency or inv.status not in ('open','pending','failed') then raise exception 'Invoice evidence mismatch'; end if;
  if p_status='Successful' then
   select * into price from public.plan_prices where id=s.plan_price_id;
   end_at:=greatest(now(),inv.period_start)+make_interval(months=>price.interval_count*case when price.interval_unit='year' then 12 else 1 end);
   update public.subscription_invoices set status='paid',paid_at=now(),period_start=greatest(now(),inv.period_start),period_end=end_at where id=inv.id;
   update public.subscriptions set status='active',current_period_start=greatest(now(),inv.period_start),current_period_end=end_at,
    grace_ends_at=end_at+make_interval(days=>(select grace_days from public.subscription_plans where id=s.plan_id)),updated_at=now() where id=s.id;
  else
   update public.subscription_invoices set status='failed' where id=inv.id;
  end if;
 end if;
 execute format('update private.%I set status=$2,provider_identifier=$3,provider_external_id=$4,updated_at=now() where id=$1',tbl) using p_id,case when p_status='Successful' then 'successful' else 'failed' end,p_identifier,p_external_id;
 update private.payment_provider_events set processing_status='processed',processed_at=now() where environment=p_environment and provider_event_id=p_event_id;
 return jsonb_build_object('status',case when p_status='Successful' then 'successful' else 'failed' end);
end; $$;

create function private.payment_history() returns setof jsonb language sql stable security definer set search_path='' as $$
 select to_jsonb(a)-'redirect_url' from private.course_payment_attempts a where private.verified() and (a.user_id=auth.uid() or private.is_admin())
 union all select to_jsonb(a)-'redirect_url' from private.subscription_payment_attempts a where private.verified() and (a.user_id=auth.uid() or private.is_admin());
$$;
create function private.cancel_membership(p_id uuid,p_cancel boolean) returns void language plpgsql security definer set search_path='' as $$
begin
 if not private.verified() then raise exception 'Verified sign-in required'; end if;
 perform pg_advisory_xact_lock(hashtextextended(auth.uid()::text,0));
 update public.subscriptions set cancel_at_period_end=p_cancel,cancelled_at=case when p_cancel then now() else null end,updated_at=now()
 where id=p_id and user_id=auth.uid();
 if not found then raise exception 'Membership unavailable'; end if;
end; $$;
create function private.refresh_memberships() returns void language plpgsql security definer set search_path='' as $$
declare s public.subscriptions; price public.plan_prices; days integer;
begin
 for s in select * from public.subscriptions where status in ('active','past_due') and current_period_end<=now() loop
  if not pg_try_advisory_xact_lock(hashtextextended(s.user_id::text,0)) then continue; end if;
  select * into s from public.subscriptions where id=s.id for update;
  if s.current_period_end>now() or s.status not in ('active','past_due') then continue; end if;
  select grace_days into days from public.subscription_plans where id=s.plan_id;
  if s.cancel_at_period_end then
   update public.subscriptions set status='cancelled',grace_ends_at=null,updated_at=now() where id=s.id;
  else
   update public.subscriptions set status=case when s.grace_ends_at>now() then 'past_due' else 'expired' end,updated_at=now() where id=s.id;
   select * into price from public.plan_prices where id=s.plan_price_id;
   if not exists(select 1 from public.subscription_invoices where subscription_id=s.id and status in ('open','pending','failed')) then
    insert into public.subscription_invoices(subscription_id,period_start,period_end,amount_minor,currency,due_at)
    values(s.id,s.current_period_end,s.current_period_end+make_interval(months=>price.interval_count*case when price.interval_unit='year' then 12 else 1 end),price.price_minor,price.currency,s.current_period_end) on conflict do nothing;
   end if;
  end if;
 end loop;
end; $$;

-- Admin prices are append-only. Existing invoices and subscriptions keep their price.
create function private.save_membership_plan(p_id uuid,p_slug text,p_name text,p_description text,p_features text[],p_active boolean,p_grace integer,p_courses uuid[],p_price bigint,p_unit text,p_count integer) returns uuid language plpgsql security definer set search_path='' as $$
declare plan uuid;
begin
 if not private.is_admin() then raise exception 'Administrator access required'; end if;
 insert into public.subscription_plans(id,slug,name,description,features,is_active,grace_days)
 values(coalesce(p_id,gen_random_uuid()),p_slug,p_name,p_description,p_features,p_active,p_grace)
 on conflict(id) do update set name=excluded.name,description=excluded.description,features=excluded.features,is_active=excluded.is_active,grace_days=excluded.grace_days,updated_at=now() returning id into plan;
 delete from public.subscription_plan_courses where plan_id=plan;
 insert into public.subscription_plan_courses select plan,unnest(p_courses) on conflict do nothing;
 if p_price is not null then
  update public.plan_prices set is_active=false where plan_id=plan and interval_unit=p_unit and interval_count=p_count;
  insert into public.plan_prices(plan_id,price_minor,interval_unit,interval_count,is_active) values(plan,p_price,p_unit,p_count,true);
 end if;
 return plan;
end; $$;

-- Every wrapper preserves the existing private-function/public-invoker pattern.
create function public.prepare_course_payment(p_course_id uuid,p_method text,p_environment text,p_expected_amount bigint) returns jsonb language sql security invoker set search_path='' as $$ select private.prepare_course_payment(p_course_id,p_method,p_environment,p_expected_amount); $$;
create function public.prepare_membership_payment(p_price_id uuid,p_method text,p_environment text,p_expected_amount bigint) returns jsonb language sql security invoker set search_path='' as $$ select private.prepare_membership_payment(p_price_id,p_method,p_environment,p_expected_amount); $$;
create function public.payment_history() returns setof jsonb language sql security invoker set search_path='' as $$ select * from private.payment_history(); $$;
create function public.cancel_membership(p_id uuid,p_cancel boolean) returns void language sql security invoker set search_path='' as $$ select private.cancel_membership(p_id,p_cancel); $$;
create function public.save_membership_plan(p_id uuid,p_slug text,p_name text,p_description text,p_features text[],p_active boolean,p_grace integer,p_courses uuid[],p_price bigint,p_unit text,p_count integer) returns uuid language sql security invoker set search_path='' as $$ select private.save_membership_plan(p_id,p_slug,p_name,p_description,p_features,p_active,p_grace,p_courses,p_price,p_unit,p_count); $$;
create function public.payment_attempt(p_id uuid) returns jsonb language sql security invoker set search_path='' as $$ select private.payment_attempt(p_id); $$;
create function public.bind_payment(p_id uuid,p_identifier text,p_redirect text) returns void language sql security invoker set search_path='' as $$ select private.bind_payment(p_id,p_identifier,p_redirect); $$;
create function public.settle_payment(p_id uuid,p_event_id text,p_environment text,p_reference uuid,p_identifier text,p_external_id text,p_status text,p_amount bigint,p_currency text,p_type text) returns jsonb language sql security invoker set search_path='' as $$ select private.settle_payment(p_id,p_event_id,p_environment,p_reference,p_identifier,p_external_id,p_status,p_amount,p_currency,p_type); $$;
create function public.refresh_memberships() returns void language sql security invoker set search_path='' as $$ select private.refresh_memberships(); $$;

do $$ declare f record; begin
 for f in select p.oid::regprocedure signature,p.proname from pg_proc p join pg_namespace n on n.oid=p.pronamespace
 where n.nspname in ('private','public') and p.proname in ('effective_course_access','prepare_course_payment','prepare_membership_invoice','prepare_membership_payment','payment_history','cancel_membership','save_membership_plan','payment_attempt','bind_payment','settle_payment','refresh_memberships') loop
  execute format('revoke all on function %s from public,anon,authenticated',f.signature);
  if f.proname in ('payment_attempt','bind_payment','settle_payment','refresh_memberships') then
   execute format('grant execute on function %s to service_role',f.signature);
  else
   execute format('grant execute on function %s to authenticated',f.signature);
  end if;
 end loop;
end $$;
-- Service-only lookup supports callbacks arriving before initiation is bound.
create function private.find_payment(p_reference text,p_identifier text) returns jsonb language sql stable security definer set search_path='' as $$
 select case when count(*)=1 then (jsonb_agg(x))->0 else null end from (
 select to_jsonb(a) x from private.course_payment_attempts a where merchant_reference::text in (p_reference,p_identifier) or provider_identifier in (p_reference,p_identifier)
 union all select to_jsonb(a) from private.subscription_payment_attempts a where merchant_reference::text in (p_reference,p_identifier) or provider_identifier in (p_reference,p_identifier)) t;
$$;
create function public.find_payment(p_reference text,p_identifier text) returns jsonb language sql security invoker set search_path='' as $$ select private.find_payment(p_reference,p_identifier); $$;
create function private.pending_payments() returns setof jsonb language plpgsql security definer set search_path='' as $$
declare item record;
begin
 if not pg_try_advisory_xact_lock(72196385) then return; end if;
 for item in select x from (select to_jsonb(a) x,updated_at from private.course_payment_attempts a where status='pending'
 union all select to_jsonb(a),updated_at from private.subscription_payment_attempts a where status='pending') t order by updated_at limit 5 loop
  if item.x ? 'order_id' then update private.course_payment_attempts set updated_at=now() where id=(item.x->>'id')::uuid;
  else update private.subscription_payment_attempts set updated_at=now() where id=(item.x->>'id')::uuid; end if;
  return next item.x;
 end loop;
end;
$$;
create function public.pending_payments() returns setof jsonb language sql security invoker set search_path='' as $$ select * from private.pending_payments(); $$;
revoke all on function private.find_payment(text,text),public.find_payment(text,text),private.pending_payments(),public.pending_payments() from public,anon,authenticated;
grant execute on function private.find_payment(text,text),public.find_payment(text,text),private.pending_payments(),public.pending_payments() to service_role;

create function private.set_course_access_days(p_id uuid,p_days integer) returns void language plpgsql security definer set search_path='' as $$
begin
 if not private.is_admin() then raise exception 'Administrator access required'; end if;
 update public.courses set access_days=p_days where id=p_id;
 if not found then raise exception 'Course not found'; end if;
end; $$;
create function public.set_course_access_days(p_id uuid,p_days integer) returns void language sql security invoker set search_path='' as $$ select private.set_course_access_days(p_id,p_days); $$;
revoke all on function private.set_course_access_days(uuid,integer),public.set_course_access_days(uuid,integer) from public,anon,authenticated;
grant execute on function private.set_course_access_days(uuid,integer),public.set_course_access_days(uuid,integer) to authenticated;
create or replace function private.complete_lesson(p_lesson_id uuid) returns jsonb language plpgsql security definer set search_path = '' as $$
declare target public.lessons; student public.profiles; required_count integer; remaining integer; cert uuid;
begin
 if auth.uid() is null or not private.verified() then raise exception 'Verified sign-in required'; end if;
 select * into target from public.lessons where id=p_lesson_id and is_published;
 if not found or not private.has_access(target.course_id) then raise exception 'Course access required'; end if;
 -- Membership learners may have no enrolment row. Serialize all completions.
 perform pg_advisory_xact_lock(hashtextextended(auth.uid()::text,0));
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
commit;
