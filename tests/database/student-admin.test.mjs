// The student admin update (database/migrations/20261116130000_student_admin.sql)
// and the learning rules it relies on, on the real baseline in an in-memory
// Postgres. Local only:  cd tests/database && npm install && npm test
import test from "node:test";
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { PGlite } from "@electric-sql/pglite";

const sql = (path) => readFile(new URL("../../database/" + path, import.meta.url), "utf8");
const admin = "10000000-0000-4000-8000-000000000001";
const student = "10000000-0000-4000-8000-000000000002";
const sessions = { [admin]: "20000000-0000-4000-8000-000000000001", [student]: "20000000-0000-4000-8000-000000000002" };

async function database() {
  const pg = new PGlite();
  await pg.exec(`
    create role anon; create role authenticated; create role service_role bypassrls;
    create schema auth;
    create table auth.users(id uuid primary key, email text, email_confirmed_at timestamptz, is_anonymous boolean default false, raw_user_meta_data jsonb default '{}');
    create table auth.sessions(id uuid primary key, user_id uuid references auth.users(id));
    create function auth.uid() returns uuid language sql stable as $$ select (nullif(current_setting('request.jwt.claims', true), '')::jsonb->>'sub')::uuid $$;
    create function auth.jwt() returns jsonb language sql stable as $$ select nullif(current_setting('request.jwt.claims', true), '')::jsonb $$;
    grant usage on schema public, auth to anon, authenticated, service_role;
    grant execute on all functions in schema auth to anon, authenticated, service_role;
  `);
  for (const file of ["schema.sql", "migrations/20260910143046_commerce_foundation.sql", "seed.sql",
    "migrations/20261116120000_admin_content.sql", "migrations/20261116130000_student_admin.sql"]) {
    await pg.exec(await sql(file));
  }
  await pg.query("insert into auth.users(id, email, email_confirmed_at, raw_user_meta_data) values ($1, 'admin@example.com', now(), $2), ($3, 'Learner@Example.com', now(), $4)",
    [admin, JSON.stringify({ full_name: "Site Admin" }), student, JSON.stringify({ full_name: "Chileshe Banda" })]);
  await pg.query("insert into auth.sessions(id, user_id) values ($1, $2), ($3, $4)", [sessions[admin], admin, sessions[student], student]);
  await pg.query("update public.profiles set role = 'admin' where id = $1", [admin]);
  return pg;
}

async function as(pg, id) {
  await pg.exec("reset role");
  await pg.query("select set_config('request.jwt.claims', $1, false)", [JSON.stringify({ sub: id, session_id: sessions[id] })]);
  await pg.exec("set role authenticated");
}

const rejects = (promise, pattern) => assert.rejects(promise, (e) => pattern.test(e.message), "expected " + pattern);

test("administrators find students by email, number or name; nobody else can", async () => {
  const pg = await database();
  await as(pg, student);
  await rejects(pg.query("select * from public.find_students('banda')"), /Administrator access required/);
  await as(pg, admin);
  const number = (await pg.query("select student_number from public.profiles where id = $1", [student])).rows[0];
  for (const query of ["learner@example.com", "banda", "chileshe", number?.student_number].filter(Boolean)) {
    const rows = (await pg.query("select * from public.find_students($1)", [query])).rows;
    assert.ok(rows.some((r) => Object.values(r)[0].id === student), "found by " + query);
  }
  await rejects(pg.query("select * from public.find_students('ab')"), /at least 3/);
  assert.equal((await pg.query("select * from public.find_students('%%%')")).rows.length, 0, "wildcards are literal");
  await pg.close();
});

test("grant, learn, complete, certificate, revoke", async () => {
  const pg = await database();
  await as(pg, admin);
  const course = (await pg.query("select id from public.courses where slug = 'graphic-design'")).rows[0].id;
  const lessons = [];
  for (const [n, title] of [[2, "One"], [3, "Two"]]) {
    const id = (await pg.query("select public.create_lesson($1, $2, 'M', $3, 'Body', 'Outcome', '{}', array['Done'], 'Q', 'A', 'T') as r", [course, title, n])).rows[0].r.id;
    await pg.query("select public.publish_lesson($1, true)", [id]);
    lessons.push(id);
  }

  await as(pg, student);
  assert.equal((await pg.query("select count(*)::int n from public.lessons")).rows[0].n, 0, "no access before enrolment");
  await rejects(pg.query("select public.self_enroll($1)", [course]), /not open for enrolment/);

  await as(pg, admin);
  await pg.query("select public.grant_enrollment($1, $2, null)", [student, course]);
  const found = (await pg.query("select * from public.find_students('learner@example.com')")).rows[0];
  assert.equal(Object.values(found)[0].enrollments[0].status, "active");

  await as(pg, student);
  const access = (await pg.query("select * from public.effective_course_access()")).rows;
  assert.deepEqual(access.map((a) => [a.course_id, a.access_source]), [[course, "grant"]]);
  assert.equal((await pg.query("select count(*)::int n from public.lessons where course_id = $1", [course])).rows[0].n, 3,
    "two lessons and the sample");
  await pg.query("select public.save_lesson_progress($1, array[true], null)", [lessons[0]]);
  let result = (await pg.query("select public.complete_lesson($1) as r", [lessons[0]])).rows[0].r;
  assert.equal(result.certificate_id, null, "one required lesson left");
  result = (await pg.query("select public.complete_lesson($1) as r", [lessons[1]])).rows[0].r;
  assert.ok(result.certificate_id, "the last required lesson issues the certificate");
  const cert = (await pg.query("select student_name, course_title from public.certificates")).rows[0];
  assert.deepEqual([cert.student_name, cert.course_title], ["Chileshe Banda", "Graphic Design"]);

  await as(pg, admin);
  await rejects(pg.query("select public.revoke_enrollment($1, $2)", [admin, course]), /no active enrolment/);
  await pg.query("select public.revoke_enrollment($1, $2)", [student, course]);
  await as(pg, student);
  await rejects(pg.query("select public.revoke_enrollment($1, $2)", [student, course]), /Administrator access required/);
  assert.equal((await pg.query("select count(*)::int n from public.lessons where course_id = $1", [course])).rows[0].n, 0,
    "access ends");
  assert.equal((await pg.query("select count(*)::int n from public.certificates")).rows[0].n, 1, "the certificate is kept");
  await rejects(pg.query("select public.self_enroll($1)", [course]), /not open for enrolment|not available/);
  await pg.close();
});
