<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policies', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('description')->nullable();
            $table->boolean('is_highlighted')->default(false);
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable(); // original name, used when downloading
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // The policies that were written into the frontend page, so employees keep seeing them.
        foreach ($this->existingPolicies() as [$title, $description, $highlighted]) {
            DB::table('policies')->insert([
                'title' => $title, 'description' => $description, 'is_highlighted' => $highlighted,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('policies');
    }

    private function existingPolicies(): array
    {
        return [
            ['Working Hours', 'The official working hours are from 9:00 AM to 6:30 PM, Monday to Friday.', false],
            ['Weekly Off', 'Weekly off days are Saturday and Sunday. However, Saturday may be a working day in case of high workload or project urgency.', false],
            ['Probation Policy', 'New employees will be on a probation period of 3 months.', false],
            ['Paid Leave Entitlement', 'Employees are entitled to 21 days of paid leave per year after completion on probation period.', false],
            ['Leave Carry Forward', 'Paid leave can be carried forward to the next year as per company policy.', false],
            ['Leave Encashment', 'Leave encashment is allowed only for the previous year\'s balance and must be claimed within the next financial year.', true],
            ['Maternity Leave', 'A maternity leave of 26 weeks is provided as per the Maternity Benefit Act. Eligibility begins after completing 3 years of continuous service.', false],
            ['Work From Home Policy', 'Work from home is not allowed without prior managerial approval.', false],
            ['Travel Reimbursement', 'Travel reimbursement is provided for official travel only, and requires pre-approval from the reporting manager.', false],
            ['Notice Period', 'The notice period for confirmed employees is 30 days.', false],
            ['Appraisal Cycle', 'The performance appraisal cycle is conducted annually, usually in the month of April.', true],
            ['Leave Approval Workflow', 'The leave approval process follows this flow: Employee → Project Manager → Co-founder.', false],
            ['Dress Code', 'The company dress code is smart casuals, appropriate for a professional environment.', false],
            ['IT Asset Usage Policy', 'Laptops/desktops are provided by the company and must be used strictly for company work, accessed with the official email ID.', false],
            ['Data Confidentiality & Non-Disclosure', 'All employees are required to maintain confidentiality of company data and sign a Data Security Agreement.', false],
            ['Social Media & Communication Policy', 'Employees are expected to refrain from sharing confidential information or engaging in behaviour that could harm the company\'s reputation on social media platforms.', false],
            ['Zero-tolerance Policy', 'Employees are expected to refrain from sharing confidential information or engaging in behaviour that could harm the company\'s reputation on social media platforms.', false],
            ['Exit Process', 'The exit process includes formal resignation or termination, handover of duties, and an exit interview.', false],
            ['Final Settlement', 'Final settlement including pending salary, leave encashment, and other dues will be processed within 45 days of the last working day.', true],
        ];
    }
};
