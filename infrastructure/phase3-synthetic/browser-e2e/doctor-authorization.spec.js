import { test, expect, login } from "./fixtures.js";

async function apiStatus(page, path, method = "GET", idempotencyKey = "") {
  return page.evaluate(async ({ path, method, idempotencyKey }) => {
    const response = await fetch(path, {
      method,
      headers: {
        Authorization: `Bearer ${localStorage.getItem("auth_token")}`,
        ...(method === "POST" ? { "Content-Type": "application/json", "Idempotency-Key": idempotencyKey } : {}),
      },
      ...(method === "POST" ? { body: "{}" } : {}),
    });
    return response.status;
  }, { path, method, idempotencyKey });
}

test("B-08 doctor queue ownership and accept", async ({ page, fx }) => {
  const receptionist = fx.users.receptionist;
  const doctor = fx.doctors.doctor;
  const otherDoctor = fx.doctors.otherDoctor;
  const patient = fx.patients.doctorQueue;
  await login(page, receptionist);
  await page.goto("/reception");
  await page.getByPlaceholder("Nhập ít nhất 2 ký tự").fill(patient.name);
  await page.getByRole("list", { name: "Kết quả tìm bệnh nhân" })
    .getByRole("button", { name: new RegExp(patient.name) }).click();
  await page.getByLabel("Bác sĩ", { exact: true }).selectOption(String(doctor.doctorId));
  const response = page.waitForResponse((r) =>
    r.url().endsWith("/api/admin/operations/walk-ins") && r.request().method() === "POST");
  await page.getByRole("button", { name: "Xác nhận tiếp nhận walk-in" }).click();
  const result = await response;
  expect(result.status()).toBe(201);
  const entryId = Number((await result.json()).queue_entry.id);
  const row = page.getByRole("row").filter({ hasText: patient.name });
  await row.getByRole("button", { name: "Gọi lượt" }).click();
  await expect(row.getByText("Đã gọi", { exact: true })).toBeVisible();
  await login(page, otherDoctor, "/doctor");
  await page.goto("/doctor/today");
  await expect(page.getByText(patient.name, { exact: true })).toHaveCount(0);
  expect(await apiStatus(page, `/api/doctor/queue-entries/${entryId}/accept`, "POST", `${fx.marker}-wrong-doctor`)).toBe(403);
  await login(page, doctor, "/doctor");
  await page.goto("/doctor/today");
  const entry = page.locator("li").filter({ hasText: patient.name });
  await expect(entry).toBeVisible();
  const accepted = page.waitForResponse((r) => r.url().endsWith(`/api/doctor/queue-entries/${entryId}/accept`));
  await entry.getByRole("button", { name: "Tiếp nhận", exact: true }).click();
  expect((await accepted).status()).toBe(201);
  await expect(page.getByText(/Encounter #.*đã được xác nhận bởi API/)).toBeVisible();
});

test("B-09 role denial and existing-record ownership", async ({ page, fx }) => {
  const receptionist = fx.users.receptionist;
  const admin = fx.users.admin;
  const doctor = fx.doctors.doctor;
  const otherDoctor = fx.doctors.otherDoctor;
  const patient = fx.patients.patient;
  const otherPatient = fx.patients.otherPatient;
  const recordId = fx.recordId;
  const path = `/api/medical-records/${recordId}`;
  await login(page, patient.user, "/profile");
  expect(await apiStatus(page, path)).toBe(200);
  expect(await apiStatus(page, "/api/admin/operations/queue")).toBe(403);
  await login(page, otherPatient.user, "/profile");
  expect(await apiStatus(page, path)).toBe(403);
  await login(page, otherDoctor, "/doctor");
  expect(await apiStatus(page, path)).toBe(403);
  await login(page, doctor, "/doctor");
  expect(await apiStatus(page, path)).toBe(200);
  await login(page, receptionist);
  expect(await apiStatus(page, path)).toBe(403);
  await login(page, admin, "/admin");
  expect(await apiStatus(page, path)).toBe(403);
});
