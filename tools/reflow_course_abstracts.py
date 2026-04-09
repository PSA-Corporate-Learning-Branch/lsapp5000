#!/usr/bin/env python3

import argparse
import csv
import json
import re
import sqlite3
from pathlib import Path


SECTION_PHRASES = [
    "Full Abstract",
    "Purpose:",
    "Description:",
    "Target Audience:",
    "Who should attend",
    "Learning Outcomes:",
    "LEARNING OUTCOMES:",
    "Learning Objectives:",
    "Outcomes:",
    "At the end of this workshop, participants will be able to do the following:",
    "At the end of this workshop, participants will learn",
    "At the end of this course",
    "Upon successful completion",
    "Upon completion of this course, participants will be able to:",
    "Upon completion of this workshop participants will be able to:",
    "Upon completion of this module, participants will:",
    "Upon completion, participants in this workshop will be able to:",
    "Upon completion, participants will be able to:",
    "Upon completion of this course, participants will",
    "Upon completion of this course,",
    "Upon completion, participants",
    "During the workshop you can expect to:",
    "In this course, you will:",
    "This course will:",
    "Participants will:",
    "Takeaways",
    "Course Content",
    "Completion Requirement:",
    "Competencies addressed in this course are:",
    "Learners will work together to:",
    "Learners will have",
    "Note:",
    "NOTE:",
]

TRAILING_PHRASES = [
    "Participants are required",
    "All government employees",
    "Both parties agreed",
    "This workshop supports",
    "Supervisors are accountable",
    "The workshop includes",
    "This workshop is for all members",
    "The Annual Review is",
    "Following a discussion",
    "Lunch will be provided.",
]

COURSE_ABSTRACT_OVERRIDES = {
    "20200326161526": (
        "Leadership presence in a virtual world is crucial, especially in times of change. "
        "This workshop is intended for those who lead teams virtually (including project teams). "
        "It is an interactive webinar led by Business and Leadership coaches and Learning Centre facilitators.\n\n"
        "Topics discussed will include:\n"
        "- Challenging your views and assumptions about leading virtually\n"
        "- Bridging distance and building trust while leading a virtual team\n"
        "- Best practices for open communication and connecting in a virtual environment\n\n"
        "This interactive webinar will address questions such as, "
        "\"How do I keep my team connected and engaged?\" "
        "\"How can I build more trusting relationships?\" "
        "\"How do I lead from a distance?\""
    ),
    "20231018124952": (
        "Fierce Coach model is a powerful, deep-dive conversation used in one-to-one coaching conversations.\n\n"
        "Apply this tool to:\n"
        "- Surface and address issues that are critical to the success of individuals, teams, and organizations.\n"
        "- Increase clarity, improve accountability, and provide an impetus for action and/or change.\n"
        "- Enable individual contributors, direct reports, and team members to come up with their own solutions and move toward desired outcomes."
    ),
}


def normalize_multiline_output(text: str) -> str:
    t = text.replace("\r\n", "\n").replace("\r", "\n")
    t = re.sub(r"\n- - ", "\n- ", t)
    t = re.sub(r"^\s*-\s+(Leadership presence in a virtual world)", r"\1", t)
    t = re.sub(
        r"Topics discussed will include:\n- (Challenging your views and assumptions about leading virtually) "
        r"(Bridging distance and building trust while leading a virtual team) "
        r"(Best practices for open communication and connecting in a virtual environment)",
        r"Topics discussed will include:\n- \1\n- \2\n- \3",
        t,
    )
    t = re.sub(r"\n{3,}", "\n\n", t)
    return t.strip()


def format_abstract(text: str) -> str:
    if not text:
        return text

    original = text
    if "\n" in text:
        return normalize_multiline_output(text)

    t = " ".join(text.replace("\r", " ").replace("\n", " ").split())
    t = re.sub(r"<p>\s*", "\n\n", t, flags=re.IGNORECASE)
    t = re.sub(r"</p>\s*", "\n\n", t, flags=re.IGNORECASE)

    # Normalize bullets and missing spaces in flattened numbered lists.
    t = t.replace("•", " • ")
    t = re.sub(r"(?<!\d)(\d+)\.(?=[A-Z])", r"\1. ", t)
    t = re.sub(r"(?<!\d)(\d+)\)(?=[A-Z])", r"\1) ", t)

    for phrase in sorted(SECTION_PHRASES, key=len, reverse=True):
        t = re.sub(r"\s+" + re.escape(phrase), "\n\n" + phrase, t)

    for phrase in TRAILING_PHRASES:
        t = re.sub(r"\s+" + re.escape(phrase), "\n\n" + phrase, t)

    # Convert flattened bullets to markdown bullets.
    t = re.sub(r"\s[•*]\s*(?=[A-Za-z_(])", "\n- ", t)
    t = re.sub(r"\s-\s*(?=[A-Za-z_(])", "\n- ", t)
    t = re.sub(r"\s\+\s*(?=[A-Za-z_(])", "\n- ", t)
    t = re.sub(r"^o(?=[A-Z])", "", t)
    t = re.sub(r"\so(?=[A-Z])", "\n- ", t)
    t = re.sub(r":\s*-\s+", ":\n- ", t)
    t = re.sub(r"\.\s*-\s+(?=[A-Z])", ".\n- ", t)
    t = re.sub(r"^-\s+([A-Z])", r"\1", t)

    # Convert semicolon-separated imperative outcomes into bullets.
    t = re.sub(r":\s+([A-Z][^:]+?;\s+[A-Z])", lambda m: ":\n- " + m.group(1).replace("; ", "\n- "), t)

    # Convert flattened numbered lists into list items.
    t = re.sub(r"\s(?=(\d+\.\s+[A-Z]))", "\n", t)
    t = re.sub(r"\s(?=(\d+\)\s+[A-Z]))", "\n", t)

    # Start bullet lists after headings like "Outcomes:" if still inline.
    t = re.sub(r"(Outcomes:)\s+([A-Z])", r"\1\n- \2", t)
    t = re.sub(r"(Learning Objectives:)\s+([A-Z])", r"\1\n- \2", t)
    t = re.sub(r"(Learning Outcomes:)\s+([A-Z])", r"\1\n- \2", t)
    t = re.sub(r"(overview of:)\s+([A-Za-z])", r"\1\n- \2", t, flags=re.IGNORECASE)
    t = re.sub(r"(includes:)\s+([A-Za-z])", r"\1\n- \2", t, flags=re.IGNORECASE)

    # Split list-like sentence runs after headings.
    heading_block_patterns = [
        r"(Upon completion of this module, participants will:)\s+- ",
        r"(Upon completion, participants in this workshop will be able to:)\s+- ",
        r"(At the end of this workshop, participants will be able to do the following:)\s+- ",
        r"(Topics discussed will include:)\s+",
        r"(Apply this tool to:)\s+",
    ]
    for pattern in heading_block_patterns:
        t = re.sub(pattern, r"\1\n- ", t)

    lines = [line.strip() for line in t.split("\n")]
    cleaned = []
    prev_list = False
    for line in lines:
        if not line:
            if cleaned and cleaned[-1] != "":
                cleaned.append("")
            prev_list = False
            continue

        is_list = bool(re.match(r"^(- |\d+\. )", line))
        if is_list and cleaned and cleaned[-1] == "" and len(cleaned) >= 2 and re.match(r"^(- |\d+\. )", cleaned[-2]):
            cleaned.pop()

        cleaned.append(line)
        prev_list = is_list

    out = "\n".join(cleaned)
    out = re.sub(r"\n{3,}", "\n\n", out).strip()
    out = out if out else original
    return normalize_multiline_output(out)


def update_csv(csv_path: Path) -> int:
    with csv_path.open(newline="", encoding="utf-8-sig") as f:
        rows = list(csv.DictReader(f))
        fieldnames = rows[0].keys() if rows else []

    changed = 0
    for row in rows:
        original = row.get("CourseAbstract", "")
        updated = format_abstract(original)
        override = COURSE_ABSTRACT_OVERRIDES.get(row.get("CourseID", ""))
        if override:
            updated = override
        if updated != original:
            row["CourseAbstract"] = updated
            changed += 1

    tmp_path = csv_path.with_suffix(".csv.tmp")
    with tmp_path.open("w", newline="", encoding="utf-8-sig") as f:
        writer = csv.DictWriter(f, fieldnames=fieldnames, quoting=csv.QUOTE_MINIMAL)
        writer.writeheader()
        writer.writerows(rows)

    tmp_path.replace(csv_path)
    return changed


def audit_diff(old_json: str | None, new_json: str | None) -> str | None:
    if old_json is None or new_json is None:
        return None
    old = json.loads(old_json) if old_json else {}
    new = json.loads(new_json) if new_json else {}
    diff = {}
    for key, val in old.items():
        new_val = new.get(key)
        if str(val or "") != str(new_val or ""):
            diff[key] = {"old": val, "new": new_val}
    for key, val in new.items():
        if key not in old:
            diff[key] = {"old": None, "new": val}
    return json.dumps(diff) if diff else None


def sync_db(csv_path: Path, db_path: Path) -> int:
    conn = sqlite3.connect(str(db_path))
    conn.create_function("audit_actor", 0, lambda: "cli")
    conn.create_function("audit_ip", 0, lambda: "cli")
    conn.create_function("audit_diff", 2, audit_diff)

    with csv_path.open(newline="", encoding="utf-8-sig") as f:
        rows = [
            (row.get("CourseAbstract"), row["CourseID"])
            for row in csv.DictReader(f)
            if row.get("CourseID")
        ]

    conn.executemany("UPDATE courses SET CourseAbstract = ? WHERE CourseID = ?", rows)
    conn.commit()
    changes = conn.total_changes
    conn.close()
    return changes


def main() -> None:
    parser = argparse.ArgumentParser(description="Reflow flattened course abstracts into readable markdown.")
    parser.add_argument("--csv", default="legacy-data/courses.csv")
    parser.add_argument("--sync-db", action="store_true")
    parser.add_argument("--db", default="storage/course_management.db")
    args = parser.parse_args()

    csv_path = Path(args.csv)
    changed = update_csv(csv_path)
    print(f"Updated {changed} abstracts in {csv_path}")

    if args.sync_db:
        changes = sync_db(csv_path, Path(args.db))
        print(f"Synced abstracts to {args.db} ({changes} row updates)")


if __name__ == "__main__":
    main()
