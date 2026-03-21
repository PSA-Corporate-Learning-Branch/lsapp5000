Schema diagram for `schema.sql`:

```mermaid
erDiagram
    people {
        TEXT IDIR PK
        TEXT Role
        TEXT Name
        TEXT Email
        TEXT Status
        TEXT Phone
        TEXT Title
        TEXT Super
        TEXT Director
        TEXT Pronouns
        TEXT Colors
        TEXT iStore
        TEXT kepler
    }

    venues {
        INTEGER VenueID PK
        TEXT VenueName
        TEXT ContactName
        TEXT BusinessPhone
        TEXT Address
        TEXT City
        TEXT StateProvince
        TEXT ZIPPostal
        TEXT email
        TEXT CancellationPolicy
        TEXT Active
        TEXT UnionStatus
        TEXT Region
        INTEGER Votes
    }

    topics {
        INTEGER id PK
        TEXT name
        TEXT slug
        INTEGER display_order
        DATETIME created_at
    }

    audiences {
        INTEGER id PK
        TEXT name
        TEXT slug
        INTEGER display_order
        DATETIME created_at
    }

    delivery_methods {
        INTEGER id PK
        TEXT name
        TEXT slug
        INTEGER display_order
        DATETIME created_at
    }

    partners {
        INTEGER id PK
        TEXT name
        TEXT slug
        TEXT description
        TEXT link
        TEXT employee_facing_contact
    }

    partner_contacts {
        INTEGER id PK
        INTEGER partner_id
        TEXT idir
        TEXT email
        TEXT name
        TEXT title
        TEXT role
        TEXT added_at
    }

    platforms {
        TEXT id PK
        TEXT name
        TEXT description
        TEXT link
    }

    courses {
        TEXT CourseID PK
        TEXT Status
        TEXT CourseName
        TEXT CourseShort
        TEXT ItemCode
        TEXT ClassTimes
        TEXT ClassDays
        TEXT ELM
        TEXT PreWork
        TEXT PostWork
        TEXT CourseOwner
        TEXT MinMax
        TEXT CourseNotes
        TEXT Requested
        TEXT RequestedBy
        TEXT EffectiveDate
        TEXT CourseDescription
        TEXT CourseAbstract
        TEXT Prerequisites
        TEXT Keywords
        TEXT Category
        TEXT Method
        TEXT elearning
        TEXT WeShip
        TEXT ProjectNumber
        TEXT Responsibility
        TEXT ServiceLine
        TEXT STOB
        INTEGER MinEnroll
        INTEGER MaxEnroll
        TEXT StartTime
        TEXT EndTime
        TEXT Color
        TEXT Featured
        TEXT Developer
        TEXT EvaluationsLink
        INTEGER LearningHubPartner
        TEXT Alchemer
        TEXT Topics
        TEXT Audience
        INTEGER topic_id
        INTEGER audience_id
        INTEGER delivery_method_id
        TEXT Levels
        TEXT Reporting
        TEXT PathLAN
        TEXT PathStaging
        TEXT PathLive
        TEXT PathNIK
        TEXT PathTeams
        TEXT isMoodle
        TEXT TaxProcessed
        TEXT TaxProcessedBy
        TEXT ELMCourseID
        TEXT Modified
        TEXT Platform
        TEXT HUBInclude
        TEXT RegistrationLink
        TEXT CourseNameSlug
        TEXT HubExpirationDate
        TEXT OpenAccessOptin
        TEXT HubIncludeSync
        TEXT HubIncludePersist
        TEXT HubPersistMessage
        TEXT HubIncludePersistState
    }

    classes {
        TEXT ClassID PK
        TEXT Status
        TEXT Requested
        TEXT RequestedBy
        TEXT Dedicated
        TEXT CourseID
        TEXT CourseName
        TEXT ItemCode
        TEXT StartDate
        TEXT EndDate
        TEXT Times
        INTEGER MinEnroll
        INTEGER MaxEnroll
        TEXT ShipDate
        TEXT Facilitating
        TEXT WebinarLink
        TEXT WebinarDate
        TEXT CourseDays
        INTEGER Enrolled
        INTEGER ReservedSeats
        INTEGER PendingApproval
        INTEGER Waitlisted
        INTEGER Dropped
        INTEGER VenueID
        TEXT VenueName
        TEXT VenueCity
        TEXT VenueAddress
        TEXT VenuePostalCode
        TEXT VenueContactName
        TEXT VenuePhone
        TEXT VenueEmail
        TEXT VenueAttention
        TEXT RequestNotes
        TEXT Shipper
        INTEGER Boxes
        REAL Weight
        TEXT Courier
        TEXT TrackingOut
        TEXT TrackingIn
        TEXT AttendanceReturned
        TEXT EvaluationsReturned
        TEXT VenueNotified
        TEXT Modified
        TEXT ModifiedBy
        TEXT Assigned
        TEXT DeliveryMethod
        TEXT CourseCategory
        TEXT Region
        TEXT CheckedBy
        TEXT ShippingStatus
        TEXT PickupIn
        TEXT avAssigned
        TEXT venueCost
        TEXT venueBEO
        TEXT StartTime
        TEXT EndTime
        TEXT CourseColor
    }

    classes_changes {
        TEXT creqID PK
        TEXT ClassID
        TEXT CourseName
        TEXT StartDate
        TEXT City
        TEXT DateRequested
        TEXT RequestedBy
        TEXT Status
        TEXT CompletedBy
        TEXT CompletedDate
        TEXT Request
        TEXT RequestType
        TEXT Response
        TEXT Scheduled
    }

    classes_notes {
        TEXT creqID PK
        TEXT ClassID
        TEXT Date
        TEXT NotedBy
        TEXT Note
    }

    courses_people {
        TEXT CourseID
        TEXT Role
        TEXT IDIR
        TEXT Date
    }

    courses_changes {
        TEXT changeid PK
        TEXT courseid
        TEXT category
        TEXT description
        TEXT scope
        INTEGER urgent
        TEXT progress
        TEXT approval_status
        TEXT assign_to
        TEXT crm_ticket_reference
        INTEGER date_created
        INTEGER date_modified
        TEXT created_by
        TEXT modified_by
    }

    courses_changes_categories {
        INTEGER id PK
        TEXT category
        TEXT guidance
        INTEGER active
        INTEGER sort_order
    }

    courses_changes_comments {
        INTEGER id PK
        TEXT changeid
        TEXT comment
        TEXT created_by
        INTEGER created_at
    }

    courses_changes_timeline {
        INTEGER id PK
        TEXT changeid
        TEXT field
        TEXT previous_value
        TEXT new_value
        TEXT changed_by
        INTEGER changed_at
    }

    courses_changes_links {
        INTEGER id PK
        TEXT changeid
        TEXT url
        TEXT description
        INTEGER created_at
    }

    courses_changes_files {
        INTEGER id PK
        TEXT changeid
        TEXT filename
        TEXT original_filename
        INTEGER uploaded_at
        TEXT uploaded_by
    }

    sync_runs {
        INTEGER sync_id PK
        DATETIME started_at
        DATETIME completed_at
        TEXT status
        INTEGER feed_courses_processed
        INTEGER database_courses_checked
        INTEGER new_courses
        INTEGER updated_courses
        INTEGER reactivated_courses
        INTEGER unchanged_courses
        INTEGER removed_from_hub
        TEXT error_message
        TEXT log_file_path
        DATETIME created_at
    }

    course_changes {
        INTEGER change_id PK
        INTEGER sync_id
        TEXT course_id
        TEXT elm_course_id
        TEXT course_name
        TEXT change_type
        TEXT field_name
        TEXT old_value
        TEXT new_value
        TEXT change_reason
        DATETIME created_at
    }

    resource_reviews {
        TEXT review_id PK
        TEXT status
        TEXT created_at
        TEXT created_by
        TEXT updated_at
        TEXT updated_by
        TEXT resource_type
        TEXT course_id FK
        TEXT resource_name
        TEXT resource_owner
        TEXT delivery_method
        TEXT duration
        TEXT audience
        TEXT topic
        TEXT learning_outcomes
        TEXT notes
        TEXT measurable_outcomes
        TEXT organizational_baseline
        TEXT learning_metric
        TEXT support_changing_skills
        TEXT principle_learner_centre
        TEXT principle_learner_centre_support
        TEXT principle_business_priority
        TEXT principle_business_priority_support
        TEXT principle_available_jit
        TEXT principle_available_jit_support
        TEXT principle_empower_growth
        TEXT principle_empower_growth_support
        TEXT principle_promote_connectedness
        TEXT principle_promote_connectedness_support
        TEXT principle_anchor_content
        TEXT principle_anchor_content_support
        TEXT principle_encourage_reflection
        TEXT principle_encourage_reflection_support
        INTEGER principle_overall_percent
        TEXT meets_accessibility
        TEXT meets_accessibility_detail
        TEXT missing_content
        TEXT missing_content_detail
        TEXT reduces_risk
        TEXT reduces_risk_detail
        TEXT significant_reach
        TEXT significant_reach_detail
        TEXT recommended_updates
        TEXT recommended_updates_detail
        TEXT uncompleted_update_risk
        TEXT resource_redirect
        TEXT resource_redirect_detail
    }

    topics ||--o{ courses : "topic_id"
    audiences ||--o{ courses : "audience_id"
    delivery_methods ||--o{ courses : "delivery_method_id"
    partners ||--o{ courses : "LearningHubPartner"
    courses ||--o{ classes : "CourseID"
    venues ||--o{ classes : "VenueID"
    classes ||--o{ classes_changes : "ClassID"
    classes ||--o{ classes_notes : "ClassID"
    courses ||--o{ courses_people : "CourseID"
    people ||--o{ courses_people : "IDIR"
    partners ||--o{ partner_contacts : "partner_id"
    courses ||--o{ courses_changes : "courseid"
    courses_changes ||--o{ courses_changes_comments : "changeid"
    courses_changes ||--o{ courses_changes_timeline : "changeid"
    courses_changes ||--o{ courses_changes_links : "changeid"
    courses_changes ||--o{ courses_changes_files : "changeid"
    sync_runs ||--o{ course_changes : "sync_id"
    courses ||--o{ course_changes : "course_id"
    courses ||--o{ resource_reviews : "course_id"
```
