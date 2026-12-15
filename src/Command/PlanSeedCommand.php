<?php

namespace App\Command;

use App\Entity\Board;
use App\Entity\Milestone;
use App\Entity\Stream;
use App\Entity\Task;
use App\Entity\TaskTag;
use App\Repository\BoardRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Loads the "Y Wal main" plan from the "People and skills by phase" boards (Dec 2026 – Aug 2027):
 * phases, streams, tags and tasks, with no dependencies between tasks — those are added by hand.
 * Safe to re-run: it stops if the board is already there, unless --reset is given, which deletes
 * that one board (and its tasks) first.
 */
#[AsCommand(name: 'app:plan:seed', description: 'Create the "Y Wal main" plan from the "People and skills by phase" boards')]
class PlanSeedCommand extends Command
{
    private const BOARD_NAME = 'Y Wal main';

    private const STREAMS = [
        'ops'       => ['Operations', '#1e6b5c'],
        'premises'  => ['Premises & Build', '#8a5a2b'],
        'funding'   => ['Funding', '#c9a227'],
        'people'    => ['People', '#6d4c9f'],
        'programme' => ['Programme & Marketing', '#c0392b'],
    ];

    private const TAGS = [
        'director'   => ['Director', '#1f2421'],
        'manager'    => ['Centre Manager', '#1e6b5c'],
        'volunteer'  => ['Volunteer', '#f3d3c0'],
        'specialist' => ['Specialist', '#dcdcef'],
    ];

    /** key => [title, deadline, colour, description] */
    private const MILESTONES = [
        'p0a' => ['Phase 0: Consents, lease and set-up', '2027-02-14', '#c0392b',
            "Before the lease is signed. Directors carry everything.\nSkills: lease and legal review · writing policies and procedures · booking system set-up · recruitment"],
        'p0b' => ['Phase 0: Build zone 1, about 4 weeks', '2027-03-14', '#e07a5f',
            "Building, buying and onboarding the manager all at once.\nSkills: site safety · supervising volunteer builders · purchasing"],
        'pa'  => ['Phase A: Bouldering for self-access members', '2027-04-14', '#9b3d8a',
            "Most of the manager's job starts here. Tight spot: about four weeks to recruit, train and DBS-check the volunteer rota before Phase B."],
        'pb'  => ['Phase B: Staffed bouldering for everyone', '2027-07-30', '#e67e22',
            "Public, families and under-18s arrive. Every slot needs a rota.\nSkills: floor supervision · reception and till · safeguarding for under-18s"],
        'pc'  => ['Phase C: Roped wall for the public', '2027-08-31', '#4a7c3a',
            "Zone 3 is built in June and July, once the Lottery grant is decided. Always supervised; opens into the August peak.\nSkills: indoor climbing instruction · equipment inspection records · group sessions"],
    ];

    /**
     * key => [milestone, stream, tag|null, title, start|null, due|null, options]
     * options: status, description.
     */
    private const TASKS = [
        // ── Dated checkpoints from the strip along the top of the boards ──
        'k_change_of_use' => ['p0a', 'premises', null, 'Change of Use to Leisure submitted', null, '2026-12-15', []],
        'k_planning'      => ['p0a', 'premises', null, 'Planning decision expected', null, '2027-01-31', []],
        'k_lease'         => ['p0a', 'ops', null, 'Lease signed', null, '2027-02-14', []],
        'k_cm_starts'     => ['p0b', 'people', null, 'Centre Manager starts', null, '2027-02-22', []],
        'k_zone1'         => ['p0b', 'premises', null, 'Zone 1 built', null, '2027-03-14', []],
        'k_phase_a'       => ['pa', 'ops', null, 'Phase A opens in zone 1', null, '2027-03-22', []],
        'k_phase_b'       => ['pb', 'ops', null, 'Phase B opens to everyone', null, '2027-04-15', []],
        'k_lottery'       => ['pb', 'funding', null, 'National Lottery decision', null, '2027-05-31', []],
        'k_phase_c'       => ['pc', 'ops', null, 'Phase C roped wall opens', null, '2027-07-31', []],

        // ── Phase 0 · Consents, lease and set-up ──
        'insurance'        => ['p0a', 'ops', 'director', 'Arrange insurance', null, '2027-02-08', []],
        'lease'            => ['p0a', 'ops', 'director', 'Landlord liaison and agree the lease', null, '2027-02-12', []],
        'recruit_cm'       => ['p0a', 'people', 'director', 'Recruit the Centre Manager', null, '2027-02-14', ['description' => 'Interview now; start date tied to the lease signing.']],
        'access_control'   => ['p0a', 'ops', 'director', 'Design access control', null, '2027-02-14', []],
        'lone_working'     => ['p0a', 'ops', 'director', 'On-call process and lone working policies', null, '2027-02-14', []],
        'booking_system'   => ['p0a', 'ops', 'director', 'Set up the booking system', null, '2027-02-14', []],
        'policies'         => ['p0a', 'ops', 'director', 'Operational guides, waivers and policies', null, '2027-02-14', []],
        'induction_content'=> ['p0a', 'ops', 'director', 'Induction content and shift checklists', null, '2027-02-14', []],
        'solicitor'        => ['p0a', 'ops', 'specialist', 'Solicitor: review the lease', null, '2027-02-12', []],
        'broker'           => ['p0a', 'ops', 'specialist', 'Insurance broker: quotes and cover', null, '2027-02-01', []],
        'suppliers'        => ['p0a', 'premises', 'specialist', 'Wall and matting suppliers: quotes and orders', null, '2027-02-14', []],
        'grants_team'      => ['p0a', 'funding', 'volunteer', 'Grants team', null, null, []],
        'launch_team'      => ['p0a', 'programme', 'volunteer', 'Launch Events team', null, null, []],
        'pr_team'          => ['p0a', 'programme', 'volunteer', 'PR team', null, null, []],

        'arr_crowdfunder'  => ['p0a', 'funding', null, 'Arrives: Crowdfunder £33,000', null, '2026-12-31', []],
        'arr_national_grid'=> ['p0a', 'funding', null, 'Arrives: National Grid Warm Spaces £5,000', null, '2026-12-31', ['description' => 'Approved.']],
        'arr_trailblazer'  => ['p0a', 'funding', null, 'Arrives: Ceredigion Trailblazer £5,100', null, '2027-01-31', ['description' => 'Approved.']],
        'apply_mgf'        => ['p0a', 'funding', 'director', 'Apply: Matthew Good Foundation £5,000', null, '2027-01-31', ['description' => 'Not yet applied.']],
        'apply_persimmon'  => ['p0a', 'funding', 'director', 'Apply: Persimmon £6,000', null, '2026-12-01', ['status' => Task::STATUS_DONE, 'description' => 'Applied, awaiting decision.']],
        'apply_wcva'       => ['p0a', 'funding', 'director', 'Apply: WCVA Cwtch Communities £18,000', null, '2026-12-01', ['status' => Task::STATUS_DONE, 'description' => 'Applied, awaiting decision.']],

        // ── Phase 0 · Build zone 1 ──
        'build_zone1'      => ['p0b', 'premises', 'director', 'Manage the zone 1 build', '2027-02-15', '2027-03-12', []],
        'buy_zone1'        => ['p0b', 'premises', 'director', 'Buy zone 1 equipment', '2027-02-15', '2027-03-05', []],
        'build_volunteers' => ['p0b', 'people', 'director', 'Organise build volunteers', null, '2027-02-19', []],
        'handover'         => ['p0b', 'people', 'director', 'Hand over the set-up work to the Centre Manager', null, '2027-03-05', []],
        'wall_installer'   => ['p0b', 'premises', 'specialist', 'Wall installer or competent build supervisor', null, '2027-02-15', []],
        'electrician'      => ['p0b', 'premises', 'specialist', 'Electrician', null, '2027-03-05', []],
        'route_set_zone1'  => ['pa',  'premises', 'specialist', 'Route setter: set zone 1', null, '2027-03-18', []],
        'inspection_zone1' => ['pa',  'premises', 'specialist', 'Inspection to sign zone 1 off before use', null, '2027-03-19', []],
        'build_days'       => ['p0b', 'premises', 'volunteer', 'Building and Premises team on supervised build days', '2027-02-15', '2027-03-12', []],
        'cm_learn'         => ['p0b', 'ops', 'manager', 'Learn the booking system and procedures', null, '2027-03-05', []],
        'cm_dbs'           => ['p0b', 'people', 'manager', 'Enhanced DBS check, safeguarding and first aid training', null, '2027-03-12', []],
        'prep_inductions'  => ['p0b', 'ops', 'manager', 'Prepare inductions for Phase A', null, '2027-03-14', []],

        'apply_lottery'    => ['p0b', 'funding', 'director', 'Apply: National Lottery People and Places £90,000', null, '2027-02-19', ['description' => 'Decision takes up to 15 weeks.']],
        'apply_sw_active'  => ['p0b', 'funding', 'director', 'Apply: Sport Wales Be Active £50,000', null, '2027-02-19', []],
        'apply_wg_cfp'     => ['p0b', 'funding', 'director', 'Apply: Welsh Government Community Facilities Programme £25,000', null, '2027-02-19', ['description' => '4-week decision.']],
        'arr_sw_match'     => ['p0b', 'funding', null, 'Arrives: Sport Wales Crowdfunder Match £15,000', null, '2027-02-28', ['description' => 'Approved.']],
        'arr_persimmon'    => ['p0b', 'funding', null, 'Arrives: Persimmon £6,000', null, '2027-02-28', []],

        // ── Phase A · Bouldering for self-access members ──
        'payroll'          => ['pa', 'people', 'director', 'Payroll and manager reviews', null, '2027-03-31', []],
        'monthly_reports'  => ['pa', 'ops', 'director', 'Monthly reports: sponsors, grants and budget', null, '2027-03-31', []],
        'coaching_pathway' => ['pa', 'programme', 'director', 'Design the coaching pathway', null, '2027-04-14', []],
        'league'           => ['pa', 'programme', 'director', 'Set up a bouldering league', null, '2027-04-14', []],
        'hs_pool'          => ['pa', 'people', 'volunteer', 'Health and safety check pool', null, '2027-03-22', []],
        'route_resets'     => ['pa', 'premises', 'specialist', 'Route setter for resets', null, null, []],
        'rota_recruit'     => ['pa', 'people', 'manager', 'Recruit, train and DBS-check the Phase B volunteer rota', '2027-03-15', '2027-04-14', ['description' => 'The tight spot: about four weeks between Phase A and Phase B.']],
        'cm_inductions'    => ['pa', 'ops', 'manager', 'Self-access and basic inductions', null, '2027-03-22', []],
        'cm_admin'         => ['pa', 'ops', 'manager', 'Membership queries, admin, waivers, bills, bookkeeping support', null, '2027-03-22', []],
        'cm_facility'      => ['pa', 'premises', 'manager', 'Facility checks and signage; book annual and deeper checks', null, '2027-03-22', []],
        'cm_safeguarding'  => ['pa', 'ops', 'manager', 'Safeguarding lead; risk assessments and incidents', null, '2027-03-22', []],
        'cm_volunteers'    => ['pa', 'people', 'manager', 'Volunteer hours; schedule route setters', null, '2027-03-22', []],
        'cm_report'        => ['pa', 'programme', 'manager', 'Report to directors; welcome members, promote events', null, '2027-03-31', []],

        'arr_wg_cfp'       => ['pa', 'funding', null, 'Arrives: Welsh Government Community Facilities £25,000', null, '2027-03-31', []],
        'arr_mgf'          => ['pa', 'funding', null, 'Arrives: Matthew Good Foundation £5,000', null, '2027-03-31', []],
        'arr_sw_active'    => ['pa', 'funding', null, 'Arrives: Sport Wales Be Active £50,000', null, '2027-04-30', []],
        'arr_wcva'         => ['pa', 'funding', null, 'Arrives: WCVA Cwtch Communities £18,000', null, '2027-04-30', []],

        // ── Phase B · Staffed bouldering for everyone ──
        'staffed_slots'    => ['pb', 'people', 'volunteer', 'Supervisors with first aid, Team Leaders and Team Members on every staffed slot', null, '2027-04-15', []],
        'hire_bouldering_coaches' => ['pb', 'people', 'director', 'Hire qualified bouldering coaches', null, '2027-04-15', []],
        'marketing'        => ['pb', 'programme', 'director', 'Marketing strategy and events calendar', null, '2027-04-15', []],
        'build_zone3'      => ['pb', 'premises', 'director', 'Manage the zone 3 (ropes) build', '2027-06-01', '2027-07-23', []],
        'cm_supervise'     => ['pb', 'ops', 'manager', 'Supervisor on open sessions', null, '2027-04-15', []],
        'cm_bookings'      => ['pb', 'ops', 'manager', 'Daily bookings and drop-ins', null, '2027-04-15', []],
        'cm_open_close'    => ['pb', 'ops', 'manager', 'Open and close the centre', null, '2027-04-15', []],
        'cm_rota'          => ['pb', 'people', 'manager', 'Recruit volunteers; run the rota', null, '2027-04-15', []],
        'cm_events'        => ['pb', 'programme', 'manager', "Set up the events calendar: kids' club, yoga groups, regular inductions", null, '2027-04-30', []],
        'cm_first_aid'     => ['pb', 'ops', 'manager', 'First aider on site', null, '2027-04-15', []],

        'arr_lottery'      => ['pb', 'funding', null, 'Arrives: National Lottery People and Places £90,000', null, '2027-05-31', ['description' => 'Pays for the zone 3 ropes build.']],

        // ── Phase C · Roped wall for the public ──
        'hire_roped_staff' => ['pc', 'people', 'director', 'Hire qualified people for roped coaching and supervision', null, '2027-07-23', []],
        'schools'          => ['pc', 'programme', 'director', 'Schools: fill taster slots, visit to raise awareness', null, '2027-08-31', []],
        'rope_inspection'  => ['pc', 'premises', 'specialist', 'Rope, harness and auto-belay inspection and servicing', null, '2027-07-28', []],
        'august_cover'     => ['pc', 'people', 'volunteer', 'Extra cover for the August peak', null, '2027-07-31', []],
        'cm_stock'         => ['pc', 'ops', 'manager', 'Purchasing and stock control; keep the shop stocked', null, '2027-07-31', []],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BoardRepository $boardRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('reset', null, InputOption::VALUE_NONE, 'Delete the existing "' . self::BOARD_NAME . '" board and its tasks first');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $existing = $this->boardRepository->findOneBy(['name' => self::BOARD_NAME]);
        if ($existing) {
            if (!$input->getOption('reset')) {
                $io->warning(sprintf('The "%s" board already exists (#%d). Run with --reset to delete and recreate it.', self::BOARD_NAME, $existing->getId()));
                return Command::SUCCESS;
            }
            // Tasks, milestones, streams and tags all cascade from the board in the database.
            $this->em->getConnection()->executeStatement('DELETE FROM board WHERE id = ?', [$existing->getId()]);
            $this->em->clear();
            $io->note('Deleted the existing board.');
        }

        $board = (new Board(self::BOARD_NAME))
            ->setDescription('Who we need, and when: the plan from the "People and skills by phase" boards, December 2026 to August 2027.');
        $this->em->persist($board);

        $streams = [];
        $i = 0;
        foreach (self::STREAMS as $key => [$name, $color]) {
            $streams[$key] = (new Stream($board, $name))->setColor($color)->setPosition($i++);
        }

        $tags = [];
        $i = 0;
        foreach (self::TAGS as $key => [$name, $color]) {
            $tags[$key] = (new TaskTag($board, $name))->setColor($color)->setPosition($i++);
        }

        $milestones = [];
        $i = 0;
        foreach (self::MILESTONES as $key => [$title, $end, $color, $description]) {
            $milestones[$key] = (new Milestone($board, $title))
                ->setDescription($description)
                ->setEndDate(new \DateTimeImmutable($end))
                ->setColor($color)
                ->setPosition($i++);
        }

        $tasks = [];
        $i = 0;
        foreach (self::TASKS as $key => [$milestone, $stream, $tag, $title, $start, $due, $options]) {
            $task = (new Task($title))
                ->setBoard($board)
                ->setMilestone($milestones[$milestone])
                ->setStream($streams[$stream])
                ->setTag($tag ? $tags[$tag] : null)
                ->setStartDate($start ? new \DateTimeImmutable($start) : null)
                ->setDueDate($due ? new \DateTimeImmutable($due) : null)
                ->setDescription($options['description'] ?? null)
                ->setPosition($i++);
            if (isset($options['status'])) {
                $task->setStatus($options['status']);
            }
            $this->em->persist($task);
            $tasks[$key] = $task;
        }

        $this->em->flush();

        $io->success(sprintf(
            'Created "%s" (#%d): %d milestones, %d streams, %d tags, %d tasks.',
            $board->getName(), $board->getId(), count($milestones), count($streams), count($tags), count($tasks),
        ));

        return Command::SUCCESS;
    }
}
