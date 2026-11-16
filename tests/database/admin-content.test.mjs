// The admin content update (database/migrations/20261116120000_admin_content.sql)
// run on the real baseline in an in-memory Postgres. Local only.
//
//   cd tests/database && npm install && npm test
import test from "node:test";
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { PGlite } from "@electric-sql/pglite";

const sql = (path) => readFile(new URL("../../database/" + path, import.meta.url), "utf8");

const admin = "10000000-0000-4000-8000-000000000001";
const student = "10000000-0000-4000-8000-000000000002";
const adminSession = "20000000-0000-4000-8000-000000000001";
const studentSession = "20000000-0000-4000-8000-000000000002";

async function database() {
  const pg = new PGlite();
  // Just enough of Supabase's auth schema for the baseline to install.
  await pg.exec(`
    create role anon; create role authenticated; create role service_role bypassrls;
    create schema auth;
    create table auth.users(id uuid primary key, email_confirmed_at timestamptz, is_anonymous boolean default false, raw_user_meta_data jsonb default '{}');
    create table auth.sessions(id uuid primary key, user_id uuid references auth.users(id));
    create function auth.uid() returns uuid language sql stable as $$ select (nullif(current_setting('request.jwt.claims', true), '')::jsonb->>'sub')::uuid $$;
    create function auth.jwt() returns jsonb language sql stable as $$ select nullif(current_setting('request.jwt.claims', true), '')::jsonb $$;
    grant usage on schema public, auth to anon, authenticated, service_role;
    grant execute on all functions in schema auth to anon, authenticated, service_role;
  `);
  await pg.exec(await sql("schema.sql"));
  await pg.exec(await sql("migrations/20260910143046_commerce_foundation.sql"));
  await pg.exec(await sql("seed.sql"));
  await pg.exec(await sql("migrations/20261116120000_admin_content.sql"));
  await pg.query("insert into auth.users(id, email_confirmed_at, raw_user_meta_data) values ($1, now(), $2), ($3, now(), $4)",
    [admin, JSON.stringify({ full_name: "Site Admin" }), student, JSON.stringify({ full_name: "A Student" })]);
  await pg.query("insert into auth.sessions(id, user_id) values ($1, $2), ($3, $4)", [adminSession, admin, studentSession, student]);
  // Administrators are made in the database, never from the website.
  await pg.query("update public.profiles set role = 'admin' where id = $1", [admin]);
  return pg;
}

async function as(pg, who) {
  await pg.exec("reset role");
  if (who === "anon") {
    await pg.query("select set_config('request.jwt.claims', '', false)");
    await pg.exec("set role anon");
    return;
  }
  const [id, session] = who === "admin" ? [admin, adminSession] : [student, studentSession];
  await pg.query("select set_config('request.jwt.claims', $1, false)", [JSON.stringify({ sub: id, session_id: session })]);
  await pg.exec("set role authenticated");
}

const course = (overrides = {}) => ({
  id: null, slug: "photography-basics", title: "Photography Basics", category: "Create", level: "Foundation",
  summary: "Take clear, well lit photos with any camera.",
  description: "Learn light, composition and editing so every photo you take for your business looks deliberate.",
  cover: "uploads/covers/photo-1a2b.webp",
  outcomes: ["Use natural light", "Compose a clear photo"], requirements: ["A phone camera"],
  syllabus: ["Light", "Composition", "Editing"], sort: 5, ...overrides,
});

async function saveCourse(pg, c) {
  const { rows } = await pg.query(
    "select public.save_course($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12) as r",
    [c.id, c.slug, c.title, c.category, c.level, c.summary, c.description, c.cover, c.outcomes, c.requirements, c.syllabus, c.sort]);
  return rows[0].r;
}

async function rejects(promise, pattern) {
  await assert.rejects(promise, (error) => pattern.test(error.message), "expected an error matching " + pattern);
}

test("the website's sample lessons are copied in, public only through sample_lesson", async () => {
  const pg = await database();
  const { rows } = await pg.query("select c.slug, l.is_sample, l.is_published, l.is_required from public.lessons l join public.courses c on c.id = l.course_id order by c.slug");
  assert.deepEqual(rows.map((r) => r.slug), ["digital-marketing", "graphic-design", "web-design-development"]);
  assert.ok(rows.every((r) => r.is_sample && r.is_published && !r.is_required), "samples are published and optional");

  await as(pg, "anon");
  const sample = (await pg.query("select public.sample_lesson('graphic-design') as s")).rows[0].s;
  assert.equal(sample.title, "Give your design a clear starting point");
  assert.equal(sample.practice.length, 3);
  assert.ok(!("video_asset_id" in sample), "the video reference never leaves the database");
  await rejects(pg.query("select * from public.lessons"), /permission denied/);
  assert.equal((await pg.query("select public.sample_lesson('no-such-course') as s")).rows[0].s, null);

  // Signed-in students without enrolment still see no lessons directly.
  await as(pg, "student");
  assert.equal((await pg.query("select count(*)::int as n from public.lessons")).rows[0].n, 0);
  await pg.close();
});

test("only an administrator can create and edit courses", async () => {
  const pg = await database();
  await as(pg, "student");
  await rejects(saveCourse(pg, course()), /Administrator access required/);
  await as(pg, "anon");
  await rejects(saveCourse(pg, course()), /permission denied/);

  await as(pg, "admin");
  const { id } = await saveCourse(pg, course());
  const created = (await pg.query("select * from public.courses where id = $1", [id])).rows[0];
  assert.equal(created.is_published, false, "a new course starts hidden");
  assert.deepEqual(created.syllabus, ["Light", "Composition", "Editing"]);

  await as(pg, "anon");
  assert.equal((await pg.query("select count(*)::int as n from public.courses where slug = 'photography-basics'")).rows[0].n, 0,
    "visitors cannot see an unpublished course");

  await as(pg, "admin");
  await saveCourse(pg, course({ id, title: "Photography for Business", outcomes: ["  Light  ", "", "Framing"] }));
  const edited = (await pg.query("select title, outcomes from public.courses where id = $1", [id])).rows[0];
  assert.equal(edited.title, "Photography for Business");
  assert.deepEqual(edited.outcomes, ["Light", "Framing"], "blank lines are dropped and items trimmed");

  await rejects(saveCourse(pg, course({ slug: "graphic-design" })), /already uses that web address/);
  await rejects(saveCourse(pg, course({ slug: "Bad Slug!" })), /lowercase letters/);
  await rejects(saveCourse(pg, course({ slug: "photo-sample" })), /cannot end in -sample/);
  await rejects(saveCourse(pg, course({ cover: "../../etc/passwd" })), /cover image/);
  await rejects(saveCourse(pg, course({ cover: "https://evil.example/x.png" })), /cover image/);
  await rejects(saveCourse(pg, course({ summary: "Short" })), /summary/);
  await rejects(saveCourse(pg, course({ syllabus: Array(31).fill("Step") })), /at most 30 items/);
  await rejects(saveCourse(pg, course({ id: "30000000-0000-4000-8000-00000000dead" })), /Course not found/);

  // Publishing still goes through the original function.
  await pg.query("select public.upsert_course($1, 'Photography for Business', 'Take clear photos.', null, true, false)", [id]);
  await as(pg, "anon");
  assert.equal((await pg.query("select count(*)::int as n from public.courses where id = $1", [id])).rows[0].n, 1);
  await pg.close();
});

test("lessons can be edited and one sample chosen per course", async () => {
  const pg = await database();
  await as(pg, "admin");
  const courseId = (await pg.query("select id from public.courses where slug = 'graphic-design'")).rows[0].id;
  const lesson = (await pg.query(
    "select public.create_lesson($1, 'Grids', 'Layout', 5, 'Body text', 'Use a grid', array['Draw one'], array['Aligned'], 'Why a grid?', 'Order', 'Paper') as r",
    [courseId])).rows[0].r.id;

  await as(pg, "student");
  await rejects(pg.query("select public.update_lesson($1, 'x', 'x', 1, 'x', 'x', '{}', '{}', 'x', 'x', 'x', true)", [lesson]), /Administrator access required/);
  await rejects(pg.query("select public.set_sample_lesson($1, $2)", [courseId, lesson]), /Administrator access required/);

  await as(pg, "admin");
  await pg.query("select public.update_lesson($1, 'Grids and columns', 'Layout', 6, 'New body', 'Use a grid well', array['Draw one', ' '], array['Aligned'], 'Why?', 'Order', 'Paper', true)", [lesson]);
  const edited = (await pg.query("select title, position, practice from public.lessons where id = $1", [lesson])).rows[0];
  assert.deepEqual([edited.title, edited.position, edited.practice], ["Grids and columns", 6, ["Draw one"]]);
  const samplePosition = (await pg.query("select position from public.lessons where course_id = $1 and is_sample", [courseId])).rows[0].position;
  await rejects(pg.query("select public.update_lesson($1, 'Grids', 'Layout', $2, 'b', 'o', '{}', '{}', 'q', 'a', 't', true)", [lesson, samplePosition]),
    /already has that position/);

  // Switching the sample moves it; the database never allows two.
  await pg.query("select public.set_sample_lesson($1, $2)", [courseId, lesson]);
  const samples = (await pg.query("select id from public.lessons where course_id = $1 and is_sample", [courseId])).rows;
  assert.deepEqual(samples.map((r) => r.id), [lesson]);
  await as(pg, "anon");
  assert.equal((await pg.query("select public.sample_lesson('graphic-design') as s")).rows[0].s, null,
    "an unpublished sample is not public");
  await as(pg, "admin");
  await pg.query("select public.publish_lesson($1, true)", [lesson]);
  await as(pg, "anon");
  assert.equal((await pg.query("select public.sample_lesson('graphic-design') as s")).rows[0].s.title, "Grids and columns");

  await as(pg, "admin");
  const other = (await pg.query("select id from public.lessons where course_id <> $1 limit 1", [courseId])).rows[0].id;
  await rejects(pg.query("select public.set_sample_lesson($1, $2)", [courseId, other]), /not found in this course/);
  await pg.exec("reset role");
  await rejects(pg.query("update public.lessons set is_sample = true where course_id = $1", [courseId]), /duplicate key|unique/);
  await as(pg, "admin");
  await pg.query("select public.set_sample_lesson($1, null)", [courseId]);
  assert.equal((await pg.query("select count(*)::int as n from public.lessons where course_id = $1 and is_sample", [courseId])).rows[0].n, 0);
  await pg.close();
});

test("the update can be applied once and changes no table grants", async () => {
  const pg = await database();
  await as(pg, "student");
  await rejects(pg.query("update public.courses set title = 'Hacked'"), /permission denied/);
  await rejects(pg.query("update public.lessons set is_sample = true"), /permission denied/);
  await as(pg, "anon");
  await rejects(pg.query("select public.save_course(null,'a','b','c','d','e','f','g','{}','{}','{}',0)"), /permission denied/);
  await pg.exec("reset role");
  await rejects(pg.exec(await sql("migrations/20261116120000_admin_content.sql")), /already exists/);
  await pg.close();
});
