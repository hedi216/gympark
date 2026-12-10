#!/usr/bin/env python3
"""Differential contract test: the same scenario against the .NET API and the Laravel API.

Usage: parity.py REFERENCE_URL CANDIDATE_URL
Both APIs must run on EMPTY databases with GYMPARK_BOOTSTRAP_ADMIN_EMAIL=admin@test.local and the
password given in PARITY_ADMIN_PASSWORD, origin http://localhost:5190, environment "testing".
Compares status, content type, cache headers, cookie attributes and the normalised JSON of every call.
"""
import datetime as dt
import http.client
import json
import os
import re
import sys
from urllib.parse import urlsplit

ORIGIN = "http://localhost:5190"
UUID = re.compile(r"[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}")
STAMP = re.compile(r"\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|\+00:00)?")
ZERO = "00000000-0000-0000-0000-000000000000"
PASSWORD = "Gp-Parity-Changed-2026!"
TODAY = dt.datetime.now(dt.timezone.utc).date()


def day(offset):
    return (TODAY + dt.timedelta(days=offset)).isoformat()


def at(offset, hour):
    return f"{day(offset)}T{hour:02d}:00:00Z"


class Run:
    """One API under test, with its own cookie jars and identifiers."""

    def __init__(self, base):
        self.base = urlsplit(base)
        self.jars = {}
        self.vars = {}
        self.log = []

    def call(self, who, method, path, body=None, headers=None, raw=None, label=None):
        connection = http.client.HTTPConnection(self.base.hostname, self.base.port, timeout=60)
        sent = {"Accept": "application/json", "X-GymPark-Request": "1", "Origin": ORIGIN}
        payload = raw
        if body is not None:
            payload = json.dumps(body)
        if payload is not None:
            sent["Content-Type"] = "application/json"
        if who in self.jars:
            sent["Cookie"] = self.jars[who]
        for key, value in (headers or {}).items():
            if value is None:
                sent.pop(key, None)
            else:
                sent[key] = value
        connection.request(method, "/api" + path, payload.encode() if payload is not None else None, sent)
        response = connection.getresponse()
        content = response.read().decode("utf-8", "replace")
        cookie_shape = None
        for key, value in response.getheaders():
            if key.lower() == "set-cookie" and value.startswith("gympark_access="):
                pair, *attributes = [part.strip() for part in value.split(";")]
                if pair != "gympark_access=":
                    self.jars[who] = pair
                else:
                    self.jars.pop(who, None)
                cookie_shape = sorted(a.lower().split("=")[0] if a.lower().startswith(("expires", "max-age")) else a.lower()
                                      for a in attributes if not a.lower().startswith("max-age"))
        try:
            data = json.loads(content) if content else None
        except ValueError:
            data = content[:200]
        content_type = (response.getheader("Content-Type") or "").split(";")[0].strip()
        cache = response.getheader("Cache-Control") or ""
        self.log.append({
            "call": label or f"{who} {method} {path}",
            "status": response.status,
            "type": content_type if content else "",
            "no_store": "no-store" in cache,
            "cookie": cookie_shape,
            "body": data,
        })
        connection.close()
        return data


def scenario(r, admin_password):
    v = r.vars
    call = r.call

    # Anonymous surface
    call("anon", "GET", "/health")
    call("anon", "GET", "/gymprofile")
    call("anon", "GET", "/public/pricing")
    call("anon", "GET", "/membershipplans")
    call("anon", "GET", f"/membershipplans/{ZERO}")
    call("anon", "GET", "/courses")
    call("anon", "GET", "/class-sessions")
    call("anon", "GET", f"/class-sessions/{ZERO}")
    call("anon", "GET", "/class-sessions?from=2026-01-01&to=2027-01-01")
    call("anon", "GET", "/class-sessions?from=nonsense")
    for path in ["/members", "/employees", "/auth/me", "/me", "/spinning/sessions", "/operations/overview",
                 "/settings/pricing", "/courses/manage", "/class-series", "/me/class-reservations"]:
        call("anon", "GET", path)
    call("anon", "POST", "/courses", {})
    call("anon", "POST", "/auth/logout")

    # Login protections and validation
    credentials = {"email": "admin@test.local", "password": admin_password}
    call("anon", "POST", "/auth/login", credentials, headers={"X-GymPark-Request": None}, label="login without custom header")
    call("anon", "POST", "/auth/login", credentials, headers={"Origin": "http://evil.test"}, label="login foreign origin")
    call("anon", "POST", "/auth/login", {}, label="login empty")
    call("anon", "POST", "/auth/login", {"email": "admin@test.local", "password": "wrong"}, label="login wrong password")
    call("anon", "POST", "/auth/login", {"email": "nobody@test.local", "password": "wrong"}, label="login unknown")

    # Forced password change
    call("admin", "POST", "/auth/login", credentials, label="admin login")
    call("admin", "GET", "/auth/me")
    for path in ["/members", "/courses", "/spinning/sessions", "/public/pricing"]:
        call("admin", "GET", path, label=f"admin before change {path}")
    change = lambda cur, new, confirm: {"currentPassword": cur, "newPassword": new, "confirmPassword": confirm}
    call("admin", "POST", "/auth/change-password", change("bad", PASSWORD, PASSWORD), label="change wrong current")
    call("admin", "POST", "/auth/change-password", change(admin_password, PASSWORD, PASSWORD + "x"), label="change mismatch")
    call("admin", "POST", "/auth/change-password", change(admin_password, "short", "short"), label="change too short")
    call("admin", "POST", "/auth/change-password", change(admin_password, "alllowercaseletters", "alllowercaseletters"), label="change weak")
    call("admin", "POST", "/auth/change-password", change(admin_password, admin_password, admin_password), label="change same")
    call("admin", "POST", "/auth/change-password", change(admin_password, PASSWORD, PASSWORD), label="change ok")
    call("admin", "GET", "/auth/me")
    call("anon", "POST", "/auth/login", credentials, label="old password rejected")

    def sign_in(who, email, temporary):
        call(who, "POST", "/auth/login", {"email": email, "password": temporary}, label=f"{who} first login")
        call(who, "GET", "/auth/me", label=f"{who} restricted me")
        call(who, "POST", "/auth/change-password", change(temporary, PASSWORD, PASSWORD), label=f"{who} change")

    # Employees (administrator only)
    call("admin", "GET", "/employees/suggest-username?firstName=%C3%89lodie&lastName=Ben%20Ali")
    call("admin", "GET", "/employees/suggest-username")
    call("admin", "POST", "/employees", {}, label="employee empty")
    call("admin", "POST", "/employees", {"email": "not-an-email"}, label="employee bad email")
    employee = call("admin", "POST", "/employees", {"email": "Employee@Test.local", "firstName": " Élodie ", "lastName": "Ben Ali", "phone": " 29 000 000 "})
    v["employee"] = employee["account"]["id"]
    second = call("admin", "POST", "/employees", {"email": "second.admin@test.local", "firstName": "Sami", "isAdmin": True})
    v["second"] = second["account"]["id"]
    sign_in("staff", "employee@test.local", employee["temporaryPassword"])
    call("staff", "GET", "/employees")
    call("staff", "POST", "/employees", {"email": "denied@test.local"})
    call("staff", "GET", "/settings/pricing")
    call("staff", "GET", "/spinning/policy")
    call("staff", "GET", "/spinning/audit")

    # Members
    call("staff", "POST", "/members", {"email": "member@test.local", "username": "Bad Name!"}, label="member bad username")
    call("staff", "POST", "/members", {"email": "member@test.local", "username": "elodie.ben.ali"}, label="member duplicate username")
    member = call("staff", "POST", "/members", {"email": "member@test.local", "firstName": "Aïcha", "lastName": "Trabelsi", "phone": "20 111 222", "role": "ADMIN"})
    v["account"], v["member"] = member["account"]["id"], member["account"]["memberId"]
    call("admin", "POST", "/employees", {"email": "MEMBER@test.local"}, label="duplicate email")
    other = call("staff", "POST", "/members", {"email": "other@test.local", "firstName": "Aïcha", "lastName": "Trabelsi"})
    v["account2"], v["member2"] = other["account"]["id"], other["account"]["memberId"]
    call("staff", "GET", "/members")
    call("staff", "GET", "/members?search=%C3%AFCHA&active=true&page=1&pageSize=1")
    call("staff", "GET", "/members?search=20%20111&page=9")
    call("staff", "GET", "/members?sanctioned=true")
    call("staff", "GET", "/members?active=maybe")
    call("admin", "GET", "/employees?pageSize=500")
    call("staff", "GET", f"/members/{v['account']}")
    call("staff", "GET", f"/members/{v['account'].upper()}", label="member upper-case id")
    call("staff", "GET", f"/members/{v['employee']}", label="employee through members")
    call("staff", "GET", "/members/not-a-guid")
    call("staff", "GET", f"/members/{ZERO}")
    call("staff", "PUT", f"/members/{v['account']}", {"email": "member@test.local", "firstName": "Aïcha", "lastName": "Gharbi", "phone": "20 333 444", "username": "aicha.g", "isActive": True})
    call("staff", "PUT", f"/members/{v['account']}", {"email": "other@test.local"}, label="edit duplicate email")
    call("staff", "POST", f"/members/{v['account']}/send-credentials", {"temporaryPassword": member["temporaryPassword"]}, label="send credentials, no SMTP")
    call("staff", "POST", f"/members/{v['account']}/send-credentials", {"temporaryPassword": "nope"}, label="send credentials, stale")
    call("admin", "PUT", f"/employees/{v['second']}", {"email": "second.admin@test.local", "firstName": "Sami", "isAdmin": False, "isActive": True})
    admin_id = call("admin", "GET", "/auth/me")["id"]
    call("admin", "POST", f"/employees/{admin_id}/deactivate", label="last admin deactivate")
    call("admin", "PUT", f"/employees/{admin_id}", {"email": "admin@test.local", "isAdmin": False, "isActive": True}, label="last admin demote")
    call("staff", "POST", f"/members/{v['account2']}/deactivate")
    call("anon", "POST", "/auth/login", {"email": "other@test.local", "password": other["temporaryPassword"]}, label="inactive login")
    call("staff", "POST", f"/members/{v['account2']}/reactivate")
    reset = call("staff", "POST", f"/members/{v['account2']}/reset-password")
    sign_in("member", "aicha.g", member["temporaryPassword"] if False else call("staff", "POST", f"/members/{v['account']}/reset-password")["temporaryPassword"])
    sign_in("member2", "other@test.local", reset["temporaryPassword"])

    # Member own data
    call("member", "GET", "/me")
    call("member", "PUT", "/me/profile", {"firstName": " Aïcha ", "lastName": "Gharbi", "phone": "20 000 000"})
    call("member", "GET", "/members")
    call("member", "POST", "/courses", {})
    call("staff", "GET", "/me")
    call("member", "GET", "/spinning/layouts")

    # Courses, series, sessions, reservations
    course = {"name": " Pump ", "description": "Force", "category": "Fitness", "coachName": "Nour", "defaultDurationMinutes": 60,
              "defaultCapacity": 1, "reservationRequired": True, "active": True, "publiclyVisible": True, "notes": "interne"}
    call("staff", "POST", "/courses", {}, label="course empty")
    call("staff", "POST", "/courses", dict(course, name="  "), label="course blank name")
    call("staff", "POST", "/courses", dict(course, defaultCapacity=0), label="course bad capacity")
    call("staff", "POST", "/courses", dict(course, imageUrl="http://x.test/a.png"), label="course http image")
    v["course"] = call("staff", "POST", "/courses", course)["id"]
    call("staff", "PUT", f"/courses/{v['course']}", dict(course, name="Duo Pump", defaultCapacity=2))
    call("staff", "PUT", f"/courses/{ZERO}", course, label="edit missing course")
    call("staff", "GET", "/courses/manage")
    call("anon", "GET", "/courses")
    series = {"courseId": v["course"], "startDate": day(3), "endDate": day(17), "recurrence": "Weekly",
              "weekdays": [(TODAY + dt.timedelta(days=3)).isoweekday() % 7], "startTime": "18:00:00", "durationMinutes": 60, "capacity": 1, "active": True}
    call("staff", "POST", "/class-series", dict(series, recurrence="Monthly"), label="series bad recurrence")
    call("staff", "POST", "/class-series", dict(series, weekdays=[]), label="series no weekday")
    call("staff", "POST", "/class-series", dict(series, endDate=day(1)), label="series bad dates")
    call("staff", "POST", "/class-series", dict(series, effectiveFrom=day(-3)), label="series past effective")
    call("staff", "POST", "/class-series", dict(series, courseId=ZERO), label="series missing course")
    call("staff", "POST", "/class-series", dict(series, startTime="18:00"), label="series time without seconds")
    v["series"] = call("staff", "POST", "/class-series", series)["id"]
    call("staff", "POST", "/class-series/generate")
    call("staff", "GET", "/class-series")
    window = f"from={day(0)}&to={day(30)}"
    sessions = call("anon", "GET", f"/class-sessions?{window}")
    call("staff", "GET", f"/class-sessions/manage?{window}")
    s = v["session"] = sessions[0]["id"]
    call("anon", "GET", f"/class-sessions/{s}")
    call("staff", "POST", f"/class-sessions/{s}/reservations", {"memberId": v["member"]})
    call("staff", "POST", f"/class-sessions/{s}/reservations", {"memberId": v["member"]}, label="book duplicate (full)")
    call("staff", "POST", f"/class-sessions/{s}/reservations", {"memberId": v["member2"]}, label="book full")
    call("staff", "GET", f"/class-sessions/{s}/reservations")
    call("member", "GET", f"/class-sessions/{s}/reservations")
    call("member", "GET", "/me/class-reservations")
    call("member", "POST", f"/me/class-reservations/{s}", {})
    edit = {"startsAt": at(3, 17), "endsAt": at(3, 18), "capacity": 2, "coachOverride": "Yas", "notesOverride": "salle B"}
    call("staff", "PUT", f"/class-sessions/{s}", edit)
    call("staff", "PUT", f"/class-sessions/{s}", dict(edit, capacity=5, endsAt=at(3, 23)), label="session too long")
    call("staff", "PUT", f"/class-sessions/{ZERO}", edit, label="edit missing session")
    call("member", "DELETE", f"/me/class-reservations/{s}")
    call("member", "DELETE", f"/me/class-reservations/{s}", label="cancel twice")
    call("staff", "POST", f"/class-sessions/{s}/reservations", {"memberId": v["member"]}, label="rebook")
    call("staff", "DELETE", f"/class-sessions/{s}/reservations/{v['member']}")
    call("staff", "PUT", f"/class-series/{v['series']}", dict(series, startTime="19:00:00", capacity=3))
    call("staff", "PUT", f"/class-series/{ZERO}", series, label="edit missing series")
    call("staff", "POST", f"/class-sessions/{sessions[1]['id']}/cancel")
    call("staff", "POST", f"/class-sessions/{ZERO}/cancel")
    call("staff", "GET", f"/class-sessions/manage?{window}", label="sessions after series edit")

    # Operations
    sub = {"planCode": "libre-1", "startDate": day(0), "amountPaid": 130}
    call("staff", "POST", f"/operations/members/{v['member']}/subscriptions", dict(sub, planCode="nope"), label="unknown plan")
    call("staff", "POST", f"/operations/members/{v['member']}/subscriptions", dict(sub, startDate="2019-01-01"), label="bad start")
    call("staff", "POST", f"/operations/members/{ZERO}/subscriptions", sub, label="subscribe missing member")
    subscription = None
    for index, code in enumerate(["libre-1", "matin-3", "seances-20", "court-2", "libre-12"]):
        data = call("staff", "POST", f"/operations/members/{v['member']}/subscriptions", dict(sub, planCode=code, startDate=f"{TODAY.year + 1}-0{index + 1}-28", amountPaid=130.5))
        subscription = subscription or data["id"]
    call("anon", "GET", "/membershipplans", label="plans after subscriptions")
    call("staff", "POST", f"/operations/subscriptions/{subscription}/cancel")
    call("staff", "POST", f"/operations/subscriptions/{ZERO}/cancel")
    call("staff", "GET", "/operations/subscriptions")
    call("staff", "POST", "/operations/payments", {"memberId": v["member"], "amount": 0, "method": ""}, label="payment invalid")
    call("staff", "POST", "/operations/payments", {"memberId": ZERO, "amount": 10, "method": "Espèces"}, label="payment missing member")
    call("staff", "POST", "/operations/payments", {"memberId": v["member"], "amount": 130.25, "method": "Espèces"})
    call("staff", "GET", "/operations/payments")
    call("staff", "POST", "/operations/attendance", {"memberId": v["member"]})
    call("staff", "POST", "/operations/attendance", {"memberId": ZERO})
    call("staff", "GET", "/operations/attendance")
    call("staff", "GET", f"/operations/members/{v['member']}")
    call("staff", "GET", f"/operations/members/{ZERO}")
    call("staff", "GET", "/operations/overview")

    # Spinning
    call("staff", "GET", "/spinning/layouts", label="layouts empty")
    call("staff", "GET", "/spinning/overview", label="spin overview empty")
    call("member", "GET", "/spinning/me", label="dashboard empty")
    call("staff", "POST", "/spinning/schedule", {"layoutId": ZERO, "startDate": day(2), "endDate": day(2), "weekdays": [0, 1, 2, 3, 4, 5, 6], "startTime": "10:00", "endTime": "11:00"}, label="schedule without layout")
    call("staff", "POST", "/spinning/layouts", {"bikes": []}, label="layout empty")
    call("staff", "POST", "/spinning/layouts", {"bikes": [{"row": 0, "column": 0}, {"row": 0, "column": 0}]}, label="layout duplicate")
    call("staff", "POST", "/spinning/layouts", {"bikes": [{"bikeId": ZERO, "row": 0, "column": 0}]}, label="layout unknown bike")
    layout = call("staff", "POST", "/spinning/layouts", {"bikes": [{"row": 1, "column": 0}, {"row": 0, "column": 1}, {"row": 0, "column": 0}]})
    v["layout"] = layout["id"]
    bikes = [b["bikeId"] for b in layout["bikes"]]
    call("staff", "POST", "/spinning/layouts", {"bikes": [{"row": 0, "column": 0}], "baseLayoutId": ZERO}, label="layout stale base")
    spin = {"layoutId": v["layout"], "startsAt": at(2, 9), "endsAt": at(2, 10)}
    call("staff", "POST", "/spinning/sessions", dict(spin, startsAt=at(-2, 9)), label="spin past")
    call("staff", "POST", "/spinning/sessions", dict(spin, layoutId=ZERO), label="spin missing layout")
    v["spin"] = call("staff", "POST", "/spinning/sessions", spin)["id"]
    call("staff", "POST", "/spinning/sessions", spin, label="spin overlap")
    schedule = {"layoutId": v["layout"], "startDate": day(4), "endDate": day(6), "weekdays": [0, 1, 2, 3, 4, 5, 6], "startTime": "18:00:00", "endTime": "19:00:00"}
    call("staff", "POST", "/spinning/schedule/preview", schedule)
    call("staff", "POST", "/spinning/schedule", dict(schedule, weekdays=[]), label="schedule no weekday")
    call("staff", "POST", "/spinning/schedule", dict(schedule, startDate=day(-5)), label="schedule past")
    call("staff", "POST", "/spinning/schedule", schedule)
    call("staff", "POST", "/spinning/schedule", schedule, label="schedule overlap")
    listed = call("member", "GET", "/spinning/sessions")
    later = v["later"] = listed[1]["id"]
    call("staff", "GET", "/spinning/manage/sessions")
    call("member", "GET", f"/spinning/sessions/{v['spin']}")
    call("member", "GET", f"/spinning/sessions/{ZERO}")
    booking = call("member", "POST", f"/spinning/sessions/{v['spin']}/reservations", {"bikeId": bikes[0]})
    v["booking"] = booking["id"]
    call("member", "POST", f"/spinning/sessions/{v['spin']}/reservations", {"bikeId": bikes[1]}, label="second bike same session")
    call("member2", "POST", f"/spinning/sessions/{v['spin']}/reservations", {"bikeId": bikes[0]}, label="taken bike")
    call("member2", "POST", f"/spinning/sessions/{v['spin']}/reservations", {"bikeId": ZERO}, label="unknown bike")
    call("member2", "POST", f"/spinning/sessions/{ZERO}/reservations", {"bikeId": bikes[0]}, label="unknown session")
    call("member2", "GET", f"/spinning/sessions/{v['spin']}")
    call("member2", "DELETE", f"/spinning/reservations/{v['booking']}", label="cancel someone else")
    other_booking = call("staff", "POST", f"/spinning/sessions/{v['spin']}/staff-reservations", {"memberId": v["member2"], "bikeId": bikes[1]})["id"]
    call("staff", "GET", f"/spinning/sessions/{v['spin']}/reservations")
    call("staff", "POST", "/spinning/layouts", {"bikes": [{"bikeId": bikes[2], "row": 0, "column": 0}]}, label="layout removes reserved bike")
    call("member", "GET", "/spinning/reservations")
    call("member", "GET", "/spinning/me")
    call("staff", "POST", f"/spinning/reservations/{v['booking']}/attendance", {"status": "Absent"}, label="attendance too early")
    call("staff", "POST", f"/spinning/reservations/{v['booking']}/attendance", {"status": "Maybe"}, label="attendance bad status")
    call("staff", "POST", f"/spinning/reservations/{ZERO}/attendance", {"status": "Absent"}, label="attendance missing")
    call("staff", "POST", f"/spinning/sessions/{v['spin']}/attendance", {"entries": [{"reservationId": v["booking"], "status": "Present"}, {"reservationId": v["booking"], "status": "Present"}]}, label="batch duplicate")
    call("staff", "POST", f"/spinning/sessions/{later}/attendance", {"entries": [{"reservationId": v["booking"], "status": "Present"}]}, label="batch wrong session")
    call("staff", "PUT", f"/spinning/sessions/{later}", {"layoutId": ZERO, "startsAt": at(5, 12), "endsAt": at(5, 13)}, label="spin change layout")
    call("staff", "PUT", f"/spinning/sessions/{later}", {"layoutId": v["layout"], "startsAt": at(2, 9), "endsAt": at(2, 10)}, label="spin edit overlap")
    call("staff", "PUT", f"/spinning/sessions/{later}", {"layoutId": v["layout"], "startsAt": at(9, 12), "endsAt": at(9, 13)})
    call("member", "DELETE", f"/spinning/reservations/{v['booking']}")
    call("member", "DELETE", f"/spinning/reservations/{v['booking']}", label="spin cancel twice")
    call("admin", "GET", "/spinning/policy")
    call("admin", "PUT", "/spinning/policy", {"cancellationEnabled": False, "cancellationDeadlineHours": 1000, "sanctionThreshold": 0}, label="policy invalid")
    call("admin", "PUT", "/spinning/policy", {"cancellationEnabled": False, "cancellationDeadlineHours": 1000})
    call("member2", "GET", "/spinning/reservations", label="cancellation disabled")
    call("admin", "PUT", "/spinning/policy", {"cancellationEnabled": True, "cancellationDeadlineHours": 1000, "sanctionsEnabled": True, "sanctionThreshold": 3})
    call("member2", "DELETE", f"/spinning/reservations/{other_booking}", label="deadline passed")
    call("staff", "POST", f"/spinning/members/{v['member']}/reset-sanction")
    call("staff", "POST", f"/spinning/members/{ZERO}/reset-sanction")
    call("staff", "GET", f"/spinning/members/{v['member']}/audit")
    call("staff", "GET", f"/spinning/members/{v['member']}")
    call("staff", "GET", f"/spinning/members/{ZERO}")
    call("staff", "POST", f"/spinning/sessions/{v['spin']}/cancel")
    call("staff", "POST", f"/spinning/sessions/{v['spin']}/cancel", label="spin cancel again")
    call("staff", "POST", f"/spinning/sessions/{ZERO}/cancel")
    call("member2", "GET", "/spinning/reservations", label="after session cancel")
    call("staff", "GET", "/spinning/overview")

    # Public pricing
    pricing = call("admin", "GET", "/settings/pricing")
    body = {"visible": True, "promotionEnabled": True, "promotionTitle": "Rentrée", "promotionMode": "Percentage", "percentage": 12.5,
            "prices": [{"id": p["id"], "standardPrice": p["standardPrice"], "promotionalPrice": p["promotionalPrice"]} for p in pricing["prices"]]}
    call("admin", "POST", "/settings/pricing/preview", body)
    call("admin", "POST", "/settings/pricing/preview", dict(body, percentage=101), label="pricing bad percentage")
    call("admin", "POST", "/settings/pricing/preview", dict(body, prices=body["prices"][1:]), label="pricing missing formula")
    call("admin", "POST", "/settings/pricing/preview", dict(body, promotionMode="Other"), label="pricing bad mode")
    call("admin", "PUT", "/settings/pricing", body)
    call("anon", "GET", "/public/pricing", label="public pricing promotion")
    call("admin", "PUT", "/settings/pricing", dict(body, visible=False))
    call("anon", "GET", "/public/pricing", label="public pricing hidden")
    call("admin", "GET", "/spinning/audit")
    call("admin", "GET", "/spinning/audit?page=2")

    # Session revocation and lockout
    call("staff", "POST", f"/members/{v['account2']}/reset-password")
    call("member2", "GET", "/auth/me", label="revoked after reset")
    call("admin", "POST", f"/employees/{v['employee']}/deactivate")
    call("staff", "GET", "/members", label="revoked after deactivation")
    stale = r.jars.get("member")
    call("member", "POST", "/auth/logout")
    r.jars["member"] = stale
    call("member", "GET", "/auth/me", label="token unusable after logout")
    for attempt in range(6):
        call("anon", "POST", "/auth/login", {"email": "admin@test.local", "password": "wrong"}, label=f"lockout {attempt}")
    call("anon", "POST", "/auth/login", {"email": "admin@test.local", "password": PASSWORD}, label="locked account")


class Normaliser:
    """Identifiers differ between runs: number them by first appearance; mask clock-dependent values."""

    def __init__(self, run):
        self.ids = {value.lower(): name for name, value in run.vars.items()}

    def uuid(self, match):
        value = match.group(0).lower()
        if value == ZERO:
            return value
        return "<%s>" % self.ids.get(value, "id")

    def walk(self, value, key=""):
        if isinstance(value, dict):
            return {k: self.walk(value[k], k) for k in sorted(value) if k != "traceId"}
        if key.startswith("$."):
            return "<binding error>"  # converter text names .NET types
        if isinstance(value, list):
            return [self.walk(item, key) for item in value]
        if isinstance(value, float) and value.is_integer():
            return int(value)
        if not isinstance(value, str):
            return value
        if key == "temporaryPassword":
            return "<temporary>" if re.fullmatch(r"Gp-7[0-9A-F]{24}", value) else value
        if key in ("memberNumber", "MemberNumber"):
            return "<number>" if re.fullmatch(r"GP-[0-9A-F]{32}", value) else value
        if key in ("CreatedAt", "LastLoginAt", "createdAt", "updatedAt", "lastLoginAt", "checkedInAt", "cancelledAt"):
            return "<instant>" if STAMP.fullmatch(value) and value.endswith("Z") else value
        value = UUID.sub(self.uuid, value)
        if key == "details":
            value = STAMP.sub("<instant>", value)
            try:
                return self.walk(json.loads(value), "payload")
            except ValueError:
                return value
        return value


def main():
    reference, candidate = Run(sys.argv[1]), Run(sys.argv[2])
    password = os.environ["PARITY_ADMIN_PASSWORD"]
    for run in (reference, candidate):
        try:
            scenario(run, password)
        except Exception as error:  # report what was recorded before the failure
            print(f"Scenario stopped on {run.base.netloc} after {len(run.log)} calls: {type(error).__name__}: {error}")
            print(json.dumps(run.log[-3:], ensure_ascii=False)[:1500])
    left, right = Normaliser(reference), Normaliser(candidate)
    differences = 0
    for a, b in zip(reference.log, candidate.log):
        x = {**a, "body": left.walk(a["body"]), "call": left.walk(a["call"])}
        y = {**b, "body": right.walk(b["body"]), "call": right.walk(b["call"])}
        if x != y:
            differences += 1
            print(f"\n### {a['call']}")
            for field in ("status", "type", "no_store", "cookie", "body"):
                if x[field] != y[field]:
                    print(f"  {field}:\n    .net    {json.dumps(x[field], ensure_ascii=False)[:600]}\n    laravel {json.dumps(y[field], ensure_ascii=False)[:600]}")
    if os.environ.get("PARITY_DUMP"):
        for name, run, norm in (("reference", reference, left), ("candidate", candidate, right)):
            with open(f"{os.environ['PARITY_DUMP']}.{name}.json", "w") as handle:
                json.dump([{**c, "body": norm.walk(c["body"]), "call": norm.walk(c["call"])} for c in run.log], handle, ensure_ascii=False, indent=1)
    print(f"\nCalls: reference={len(reference.log)} candidate={len(candidate.log)} differences={differences}")
    sys.exit(0 if differences == 0 and len(reference.log) == len(candidate.log) else 1)


if __name__ == "__main__":
    main()
