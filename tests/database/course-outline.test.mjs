// The public course outline (database/migrations/20261120090000_course_outline.sql)
// on the real baseline in an in-memory Postgres. Local only:
//   cd tests/database && npm install && npm test
import test from "node:test";
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { PGlite } from "@electric-sql/pglite";

const sql = (path) => readFile(new URL("../../database/" + path, import.meta.url), "utf8");
const admin = "10000000-0000-4000-8000-000000000001";
const session = "20000000-0000-4000-8000-000000000001";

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
    "migrations/20261117063000_admin_content.sql", "migrations/20261117063012_student_admin.sql",
    "migrations/20261120090000_course_outline.sql"]) {
    await pg.exec(await sql(file));
  }
  await pg.query("insert into auth.users(id, email, email_confirmed_at, raw_user_meta_data) values ($1, 'admin@example.com', now(), $2)",
    [admin, JSON.stringify({ full_name: "Site Admin" })]);
  await pg.query("insert into auth.sessions(id, user_id) values ($1, $2)", [session, admin]);
  await pg.query("update public.profiles set role = 'admin' where id = $1", [admin]);
  return pg;
}

async function asAdmin(pg) {
  await pg.exec("reset role");
  await pg.query("select set_config('request.jwt.claims', $1, false)", [JSON.stringify({ sub: admin, session_id: session })]);
  await pg.exec("set role authenticated");
}

async function asVisitor(pg) {
  await pg.exec("reset role");
  await pg.query("select set_config('request.jwt.claims', '', false)");
  await pg.exec("set role anon");
}

test("visitors see published lesson titles in order, and nothing else", async () => {
  const pg = await database();
  await asAdmin(pg);
  const course = (await pg.query("select id from public.courses where slug = 'graphic-design'")).rows[0].id;
  const published = (await pg.query("select public.create_lesson($1, 'Published one', 'Module A', 5, 'SECRET BODY', 'Outcome', '{}', array['Done'], 'Q', 'SECRET ANSWER', 'T') as r", [course])).rows[0].r.id;
  await pg.query("select public.publish_lesson($1, true)", [published]);
  await pg.query("select public.create_lesson($1, 'Draft lesson', 'Module A', 6, 'Body', 'Outcome', '{}', '{}', 'Q', 'A', 'T')", [course]);

  await asVisitor(pg);
  await assert.rejects(pg.query("select count(*) from public.lessons"), /permission denied/, "lessons stay closed to visitors");
  const outline = (await pg.query("select public.course_outline('graphic-design') as o")).rows[0].o;
  const titles = outline.map((l) => l.title);
  assert.ok(titles.includes("Published one"), "a published lesson is listed");
  assert.ok(!titles.includes("Draft lesson"), "a draft is not listed");
  assert.deepEqual(outline.map((l) => l.position), [...outline.map((l) => l.position)].sort((a, b) => a - b), "in order");
  assert.ok(outline.some((l) => l.is_sample), "the free sample is marked");
  for (const lesson of outline) {
    assert.deepEqual(Object.keys(lesson).sort(), ["has_video", "is_sample", "module_title", "position", "title"]);
  }
  assert.ok(!JSON.stringify(outline).includes("SECRET"), "no lesson text or answers");

  await pg.exec("reset role");
  await pg.query("update public.courses set is_published = false where id = $1", [course]);
  await asVisitor(pg);
  assert.deepEqual((await pg.query("select public.course_outline('graphic-design') as o")).rows[0].o, [], "an unpublished course has no outline");
  assert.deepEqual((await pg.query("select public.course_outline('no-such-course') as o")).rows[0].o, []);
  await pg.close();
});
