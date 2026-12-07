<?php
declare(strict_types=1);

namespace App;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class ScheduleService
{
    private const ACTIVE_APPOINTMENTS = "status NOT IN ('rejected','cancelled','expired')";
    private readonly DateTimeZone $timezone;

    public function __construct(private readonly PDO $pdo)
    {
        $this->timezone = new DateTimeZone('Asia/Tehran');
    }

    public function weekly(): array
    {
        $defaultStart = (string)Settings::get('schedule_default_start', '09:00');
        $defaultEnd = (string)Settings::get('schedule_default_end', '22:00');
        $defaultInterval = (int)Settings::get('schedule_default_interval', 60);
        try { ScheduleRules::validateShift($defaultStart, $defaultEnd, $defaultInterval); }
        catch (RuntimeException) { $defaultStart='09:00'; $defaultEnd='22:00'; $defaultInterval=60; }

        $rows = $this->pdo->query('SELECT day_of_week,shift_start,shift_end,active,COALESCE(slot_interval_minutes,60) AS slot_interval_minutes FROM business_hours ORDER BY day_of_week,shift_start,id')->fetchAll();
        $byDay = [];
        foreach ($rows as $row) $byDay[(int)$row['day_of_week']][] = $row;
        $days = [];
        for ($day=0; $day<=6; $day++) {
            $dayRows = $byDay[$day] ?? [];
            $activeRows = array_values(array_filter($dayRows, static fn(array $row): bool => (bool)$row['active']));
            $sourceRows = $activeRows ?: array_slice($dayRows, 0, 1);
            $shifts = [];
            foreach (array_slice($sourceRows, 0, 2) as $row) {
                $shifts[] = [
                    'start'=>(string)$row['shift_start'],
                    'end'=>(string)$row['shift_end'],
                ];
            }
            if (!$shifts) $shifts[] = ['start'=>$defaultStart,'end'=>$defaultEnd];
            $interval = (int)($sourceRows[0]['slot_interval_minutes'] ?? $defaultInterval);
            $slotCount = 0;
            if ($activeRows) foreach ($shifts as $shift) {
                $slotCount += count(ScheduleRules::startTimes(Helpers::today(),$shift['start'],$shift['end'],$interval));
            }
            $days[] = [
                'day'=>$day,
                'name'=>Jalali::WEEKDAYS[$day],
                'active'=>(bool)$activeRows,
                'mode'=>count($shifts) > 1 ? 'split' : 'single',
                'start'=>$shifts[0]['start'],
                'end'=>$shifts[0]['end'],
                'second_start'=>$shifts[1]['start'] ?? '14:00',
                'second_end'=>$shifts[1]['end'] ?? '20:00',
                'shifts'=>$shifts,
                'interval'=>$interval,
                'slot_count'=>$slotCount,
            ];
        }
        return [
            'days'=>$days,
            'defaults'=>[
                'start'=>$defaultStart,
                'end'=>$defaultEnd,
                'interval'=>$defaultInterval,
                'advance_days'=>max(2,min(365,(int)Settings::get('advance_booking_days',60))),
                'public_booking_days'=>max(3,min(10,(int)Settings::get('public_booking_days',3))),
            ],
        ];
    }

    public function saveWeekly(array $payload, bool $confirmed, ?int $adminId): array
    {
        $days = $this->normalizeDays($payload['days'] ?? null);
        $defaultStart = trim((string)($payload['default_start'] ?? ''));
        $defaultEnd = trim((string)($payload['default_end'] ?? ''));
        $defaultInterval = $this->positiveInteger($payload['default_interval'] ?? null, 'فاصله پیش‌فرض');
        $advanceDays = $this->positiveInteger($payload['advance_days'] ?? null, 'افق رزرو');
        $publicBookingDays = $this->positiveInteger($payload['public_booking_days'] ?? Settings::get('public_booking_days', 3), 'تعداد روزهای فرم رزرو');
        ScheduleRules::validateShift($defaultStart,$defaultEnd,$defaultInterval);
        if ($advanceDays < 2 || $advanceDays > 365) throw new RuntimeException('افق رزرو باید بین ۲ تا ۳۶۵ روز باشد.');
        if ($publicBookingDays < 3 || $publicBookingDays > 10) throw new RuntimeException('تعداد روزهای فرم رزرو باید بین ۳ تا ۱۰ روز باشد.');

        $affected = $this->appointmentsAffectedByWeekly($days);
        if ($affected && !$confirmed) return $this->confirmation('با این تغییر، برخی رزروهای آینده خارج از ساعت کاری قرار می‌گیرند. خود رزروها حذف نمی‌شوند.', $affected);

        $old = $this->weekly();
        Database::transaction(function(PDO $pdo) use ($days,$defaultStart,$defaultEnd,$defaultInterval,$advanceDays,$publicBookingDays,$adminId): void {
            $pdo->exec('DELETE FROM business_hours');
            $insert = $pdo->prepare('INSERT INTO business_hours(day_of_week,shift_start,shift_end,slot_interval_minutes,active,created_at,updated_at) VALUES(:day,:start,:end,:interval,:active,:now,:now)');
            $now = date('Y-m-d H:i:s');
            foreach ($days as $day=>$row) {
                $shifts = $row['active'] ? $row['shifts'] : [array_slice($row['shifts'][0], 0, 2)];
                foreach ($shifts as $shift) $insert->execute([
                    'day'=>$day,'start'=>$shift['start'],'end'=>$shift['end'],'interval'=>$row['interval'],
                    'active'=>$row['active']?1:0,'now'=>$now,
                ]);
            }
            Settings::setMany([
                'schedule_default_start'=>['value'=>$defaultStart,'type'=>'string'],
                'schedule_default_end'=>['value'=>$defaultEnd,'type'=>'string'],
                'schedule_default_interval'=>['value'=>$defaultInterval,'type'=>'integer'],
                'slot_interval_minutes'=>['value'=>$defaultInterval,'type'=>'integer'],
                'advance_booking_days'=>['value'=>$advanceDays,'type'=>'integer'],
                'public_booking_days'=>['value'=>$publicBookingDays,'type'=>'integer'],
            ],$adminId);
        },true);
        $new = $this->weekly();
        Audit::log('update','booking_schedule',null,$old,$new);
        return ['success'=>true,'message'=>'برنامه هفتگی با موفقیت ذخیره شد.','weekly'=>$new,'affected_preserved'=>count($affected)];
    }

    public function copyWeekly(int $sourceDay, array $targetDays, bool $confirmed, ?int $adminId, ?array $sourceInput = null): array
    {
        if ($sourceDay < 0 || $sourceDay > 6) throw new RuntimeException('روز مبدأ معتبر نیست.');
        $targets = array_values(array_unique(array_filter(array_map('intval',$targetDays), static fn(int $d): bool=>$d>=0&&$d<=6&&$d!==$sourceDay)));
        sort($targets);
        if (!$targets) throw new RuntimeException('حداقل یک روز مقصد انتخاب کنید.');
        $weekly = $this->weekly();
        $source = $sourceInput === null
            ? $this->normalizeDay($weekly['days'][$sourceDay], $sourceDay)
            : $this->normalizeDay($sourceInput, $sourceDay);
        $days = [];
        foreach ($weekly['days'] as $row) $days[(int)$row['day']] = $this->normalizeDay($row, (int)$row['day']);
        foreach ($targets as $target) $days[$target] = $source;
        $affected = $this->appointmentsAffectedByWeekly($days, $targets);
        if ($affected && !$confirmed) return $this->confirmation('اعمال برنامه روی روزهای مقصد، چند رزرو آینده را خارج از الگو قرار می‌دهد. رزروها حذف نمی‌شوند.', $affected);

        Database::transaction(function(PDO $pdo) use($source,$targets): void {
            $now=date('Y-m-d H:i:s');
            $delete=$pdo->prepare('DELETE FROM business_hours WHERE day_of_week=:day');
            $insert=$pdo->prepare('INSERT INTO business_hours(day_of_week,shift_start,shift_end,slot_interval_minutes,active,created_at,updated_at) VALUES(:day,:start,:end,:interval,:active,:now,:now)');
            foreach($targets as$day){
                $delete->execute(['day'=>$day]);
                $shifts=$source['active']?$source['shifts']:[$source['shifts'][0]];
                foreach($shifts as$shift)$insert->execute(['day'=>$day,'start'=>$shift['start'],'end'=>$shift['end'],'interval'=>$source['interval'],'active'=>$source['active']?1:0,'now'=>$now]);
            }
        },true);
        Audit::log('copy','booking_schedule',null,['source_day'=>$sourceDay],['target_days'=>$targets,'active'=>$source['active'],'mode'=>$source['mode'],'shifts'=>$source['shifts'],'interval'=>$source['interval']]);
        return ['success'=>true,'message'=>'برنامه روز مبدأ روی '.Helpers::faNumber(count($targets)).' روز انتخاب‌شده ذخیره شد.','weekly'=>$this->weekly(),'affected_preserved'=>count($affected)];
    }

    public function month(int $jy, int $jm): array
    {
        if ($jy < 1200 || $jy > 1700 || $jm < 1 || $jm > 12) throw new RuntimeException('ماه شمسی معتبر نیست.');
        [$start,$endExclusive]=Jalali::monthRange($jy,$jm);
        $daysInMonth=Jalali::daysInMonth($jy,$jm);
        $firstOffset=ScheduleRules::weekday($start);
        $appointmentCounts=$this->countAppointmentsByDate($start,$endExclusive);
        $blockedCounts=$this->countBlocksByDate($start,$endExclusive);
        $days=[];
        for($day=1;$day<=$daysInMonth;$day++){
            $iso=Jalali::jalaliToIso($jy,$jm,$day);
            $effective=$this->effectiveSchedule($iso);
            $appointmentCount=(int)($appointmentCounts[$iso]??0);
            $blockedCount=(int)($blockedCounts[$iso]??0);
            $isClosed=$effective['closed']||!$effective['shifts'];
            $status=$isClosed?'closed':($appointmentCount>0?'reserved':($blockedCount>0?'blocked':'open'));
            $days[]=[
                'iso'=>$iso,'day'=>$day,'weekday'=>ScheduleRules::weekday($iso),
                'is_today'=>$iso===Helpers::today(),'is_past'=>$iso<Helpers::today(),
                'status'=>$status,'appointment_count'=>$appointmentCount,'blocked_count'=>$blockedCount,
                'has_override'=>$effective['source']==='override',
            ];
        }
        return [
            'jy'=>$jy,'jm'=>$jm,'month_name'=>Jalali::MONTHS[$jm],'label'=>Jalali::MONTHS[$jm].' '.Helpers::faNumber($jy),
            'days_in_month'=>$daysInMonth,'first_offset'=>$firstOffset,'days'=>$days,
            'today'=>Helpers::today(),
        ];
    }

    public function day(string $date): array
    {
        $this->assertIsoDate($date);
        $effective=$this->effectiveSchedule($date);
        $appointments=$this->appointmentsForDate($date);
        $blocks=$this->blocksForDate($date);
        $now=Helpers::now();
        $slots=[];
        $baseTimes=[];
        foreach($effective['shifts'] as$shift){
            $interval=(int)$shift['slot_interval_minutes'];
            foreach(ScheduleRules::startTimes($date,(string)$shift['shift_start'],(string)$shift['shift_end'],$interval)as$time){
                $end=$this->slotEnd($date,$time,$interval,(string)$shift['shift_end']);
                $key=$time.'-'.$end;
                if(isset($slots[$key]))continue;
                $baseTimes[$time]=true;
                $slot=$this->makeSlot($date,$time,$end,$appointments,$blocks,$now,false);
                if($effective['closed']&&!$slot['has_reservation']&&!$slot['is_past']){
                    $slot['status']='blocked';$slot['is_blocked']=true;$slot['closed_by_day']=true;
                }
                $slots[$key]=$slot;
            }
        }
        // Never hide an existing appointment merely because a schedule was later changed or closed.
        foreach($appointments as$appointment){
            $time=substr((string)$appointment['start_time'],0,5);
            if(isset($baseTimes[$time]))continue;
            $end=substr((string)$appointment['end_time'],0,5);
            $key=$time.'-'.$end;
            $slots[$key]=$this->makeSlot($date,$time,$end,$appointments,$blocks,$now,true);
        }
        $slots=array_values($slots);
        usort($slots,static fn(array$a,array$b):int=>strcmp($a['time'],$b['time']));
        $stats=['total'=>0,'available'=>0,'blocked'=>0,'reserved'=>0,'past'=>0];
        foreach($slots as$slot){$stats['total']++;$stats[$slot['status']]++;}
        $completed=0;foreach($appointments as$a)if($a['status']==='completed')$completed++;
        $stats['completed']=$completed;
        [$jy,$jm,$jd]=Jalali::isoToJalali($date);
        $override=$effective['override'];
        $customBlocks=[];
        foreach($blocks as$block)if((string)$block['block_type']!=='slot')$customBlocks[]=[
            'id'=>(int)$block['id'],
            'start'=>substr((string)$block['starts_at'],11,5),
            'end'=>substr((string)$block['ends_at'],11,5),
            'reason'=>(string)($block['reason']??'بازه بسته مدیر'),
        ];
        return [
            'iso'=>$date,
            'jalali'=>['jy'=>$jy,'jm'=>$jm,'jd'=>$jd,'label'=>Jalali::weekdayFromIso($date).'، '.Jalali::formatIso($date)],
            'is_today'=>$date===Helpers::today(),'is_past'=>$date<Helpers::today(),
            'within_mutation_window'=>$this->withinMutationWindow($date),
            'source'=>$effective['source'],'source_label'=>$effective['source']==='override'?'برنامه اختصاصی این تاریخ':'برنامه هفتگی',
            'closed'=>$effective['closed']||!$effective['shifts'],'explicitly_closed'=>$effective['closed'],
            'override'=>$override?[
                'is_closed'=>(bool)$override['is_closed'],'start'=>$override['shift_start'],'end'=>$override['shift_end'],
                'interval'=>$override['slot_interval_minutes']===null?null:(int)$override['slot_interval_minutes'],
            ]:null,
            'effective_shifts'=>$effective['shifts'],'slots'=>$slots,'stats'=>$stats,'custom_blocks'=>$customBlocks,
            'appointment_count'=>count($appointments),
        ];
    }

    public function overview(): array
    {
        $today=Helpers::today();
        $day=$this->day($today);
        $stmt=$this->pdo->prepare("SELECT
            SUM(CASE WHEN ".self::ACTIVE_APPOINTMENTS." THEN 1 ELSE 0 END) AS bookings,
            SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) AS completed
            FROM appointments WHERE appointment_date=:date");
        $stmt->execute(['date'=>$today]);$row=$stmt->fetch()?:[];
        return [
            'date'=>$today,'today_bookings'=>(int)($row['bookings']??0),
            'available_slots'=>(int)$day['stats']['available'],'closed_slots'=>(int)$day['stats']['blocked'],
            'completed_bookings'=>(int)($row['completed']??0),
        ];
    }

    public function blockSlots(string $date, array $times, bool $confirmed, ?int $adminId): array
    {
        $this->assertMutableDate($date);
        $times=$this->normalizeTimes($times);
        $day=$this->day($date);
        $available=[];foreach($day['slots']as$slot)$available[$slot['time']]=$slot;
        $selected=[];$reserved=[];
        foreach($times as$time){
            if(!isset($available[$time]))throw new RuntimeException('ساعت '.$time.' در برنامه این روز وجود ندارد.');
            $slot=$available[$time];
            if($slot['is_past'])throw new RuntimeException('ساعت گذشته را نمی‌توان مسدود کرد.');
            $selected[]=$slot;if($slot['has_reservation'])$reserved[]=$slot;
        }
        if($reserved&&!$confirmed)return$this->confirmation('حداقل یکی از ساعت‌ها رزرو ثبت‌شده دارد. مسدودسازی فقط رزرو جدید را متوقف می‌کند و اطلاعات رزرو موجود دست‌نخورده می‌ماند.',array_map(static fn(array$s):array=>['time'=>$s['time'],'tracking_code'=>$s['appointments'][0]['tracking_code']??null],$reserved));
        $inserted=Database::transaction(function(PDO$pdo)use($date,$selected,$adminId):int{
            $stmt=$pdo->prepare("INSERT INTO blocked_times(starts_at,ends_at,reason,block_type,created_by,created_at,updated_at)VALUES(:start,:end,:reason,'slot',:admin,:now,:now) ON DUPLICATE KEY UPDATE id=id");
            $now=date('Y-m-d H:i:s');$count=0;foreach($selected as$slot){$stmt->execute(['start'=>$date.' '.$slot['time'],'end'=>$date.' '.$slot['end_time'],'reason'=>'بسته‌شده از تقویم رزرو','admin'=>$adminId,'now'=>$now]);$count+=$stmt->rowCount();}return$count;
        },true);
        Audit::log('block','booking_slot',null,null,['date'=>$date,'times'=>$times,'inserted'=>$inserted,'booked_slots_preserved'=>count($reserved)]);
        $message=$inserted===0?'ساعت‌های انتخاب‌شده از قبل مسدود بودند.':Helpers::faNumber($inserted).' ساعت برای این تاریخ بسته شد.';
        return['success'=>true,'message'=>$message,'changed_count'=>$inserted,'day'=>$this->day($date)];
    }

    public function unblockSlots(string $date,array$times,?int$adminId):array
    {
        $this->assertMutableDate($date);$times=$this->normalizeTimes($times);
        $deleted=Database::transaction(function(PDO$pdo)use($date,$times):int{
            $stmt=$pdo->prepare("DELETE FROM blocked_times WHERE block_type='slot' AND starts_at LIKE :start");$count=0;
            foreach($times as$time){$stmt->execute(['start'=>$date.' '.$time.'%']);$count+=$stmt->rowCount();}return$count;
        },true);
        $day=$this->day($date);$remaining=0;foreach($day['slots']as$slot)if(in_array($slot['time'],$times,true)&&$slot['is_blocked'])$remaining++;
        Audit::log('unblock','booking_slot',null,null,['date'=>$date,'times'=>$times,'deleted'=>$deleted,'still_blocked'=>$remaining]);
        if($deleted===0)$message=$remaining?'این ساعت‌ها با یک مسدودی بازه‌ای بسته‌اند و مسدودی دستی قابل‌برداشتن نداشتند.':'ساعت‌های انتخاب‌شده مسدودی دستی نداشتند.';
        else$message=$remaining?Helpers::faNumber($deleted).' مسدودی دستی برداشته شد؛ '.Helpers::faNumber($remaining).' ساعت به‌دلیل مسدودی بازه‌ای همچنان بسته است.':'مسدودی دستی '.Helpers::faNumber($deleted).' ساعت برداشته شد.';
        return['success'=>true,'message'=>$message,'changed_count'=>$deleted,'remaining_blocked'=>$remaining,'day'=>$day];
    }

    public function blockRange(string$date,string$start,string$end,bool$confirmed,?int$adminId):array
    {
        $this->assertMutableDate($date);
        if(!ScheduleRules::isTime($start)||!ScheduleRules::isTime($end)||$start>=$end)throw new RuntimeException('شروع و پایان بازه دلخواه معتبر نیست.');
        if(new DateTimeImmutable($date.' '.$end,$this->timezone)<=Helpers::now())throw new RuntimeException('بازه‌ای که کامل گذشته است قابل مسدودسازی نیست.');
        $appointments=array_values(array_filter($this->appointmentsForDate($date),static fn(array$a):bool=>$a['start_time']<$end&&$a['end_time']>$start));
        if($appointments&&!$confirmed)return$this->confirmation('این بازه با رزرو ثبت‌شده هم‌پوشانی دارد. بستن بازه فقط رزرو جدید را متوقف می‌کند و نوبت‌های موجود حفظ می‌شوند.',$this->confirmationAppointments($appointments));
        $saved=Database::transaction(function(PDO$pdo)use($date,$start,$end,$adminId):array{
            $startsAt=$date.' '.$start;$endsAt=$date.' '.$end;
            $find=$pdo->prepare("SELECT id,starts_at,ends_at FROM blocked_times WHERE block_type='legacy' AND starts_at<=:end AND ends_at>=:start ORDER BY starts_at");
            $find->execute(['start'=>$startsAt,'end'=>$endsAt]);$overlaps=$find->fetchAll();
            foreach($overlaps as$row){if($row['starts_at']<$startsAt)$startsAt=(string)$row['starts_at'];if($row['ends_at']>$endsAt)$endsAt=(string)$row['ends_at'];}
            if($overlaps){$ids=array_column($overlaps,'id');$marks=implode(',',array_fill(0,count($ids),'?'));$pdo->prepare("DELETE FROM blocked_times WHERE id IN ($marks)")->execute($ids);}
            $now=date('Y-m-d H:i:s');$insert=$pdo->prepare("INSERT INTO blocked_times(starts_at,ends_at,reason,block_type,created_by,created_at,updated_at)VALUES(:start,:end,:reason,'legacy',:admin,:now,:now) ON DUPLICATE KEY UPDATE id=id");
            $insert->execute(['start'=>$startsAt,'end'=>$endsAt,'reason'=>'بازه دلخواه بسته‌شده از تقویم رزرو','admin'=>$adminId,'now'=>$now]);
            return['id'=>(int)$pdo->lastInsertId(),'start'=>substr($startsAt,11,5),'end'=>substr($endsAt,11,5),'merged'=>count($overlaps)];
        },true);
        Audit::log('block','booking_time_range',$saved['id'],null,['date'=>$date,'start'=>$saved['start'],'end'=>$saved['end'],'merged'=>$saved['merged'],'booked_appointments_preserved'=>count($appointments)]);
        return['success'=>true,'message'=>'بازه '.Helpers::faNumber($saved['start']).' تا '.Helpers::faNumber($saved['end']).' برای رزرو جدید بسته شد.','day'=>$this->day($date)];
    }

    public function unblockRange(string$date,int$id,?int$adminId):array
    {
        $this->assertMutableDate($date);if($id<=0)throw new RuntimeException('شناسه بازه بسته معتبر نیست.');
        $stmt=$this->pdo->prepare("SELECT * FROM blocked_times WHERE id=:id AND block_type='legacy' AND starts_at>=:start AND starts_at<:end");
        $stmt->execute(['id'=>$id,'start'=>$date.' 00:00','end'=>$date.' 23:59:59']);$old=$stmt->fetch();
        if(!$old)throw new RuntimeException('بازه بسته این تاریخ پیدا نشد.');
        $this->pdo->prepare("DELETE FROM blocked_times WHERE id=:id AND block_type='legacy'")->execute(['id'=>$id]);
        Audit::log('unblock','booking_time_range',$id,['date'=>$date,'start'=>$old['starts_at'],'end'=>$old['ends_at']],['removed'=>true]);
        return['success'=>true,'message'=>'بازه دلخواه دوباره برای محاسبه ظرفیت باز شد.','day'=>$this->day($date)];
    }

    public function closeDay(string$date,bool$confirmed,?int$adminId):array
    {
        $this->assertMutableDate($date);$appointments=$this->appointmentsForDate($date);
        if($appointments&&!$confirmed)return$this->confirmation('این تاریخ رزرو ثبت‌شده دارد. بستن روز، رزروها را حذف یا لغو نمی‌کند و فقط رزرو جدید را متوقف می‌کند.',$this->confirmationAppointments($appointments));
        $old=$this->overrideForDate($date);
        Database::transaction(function(PDO$pdo)use($date,$adminId):void{
            $now=date('Y-m-d H:i:s');$stmt=$pdo->prepare("INSERT INTO schedule_overrides(override_date,is_closed,shift_start,shift_end,slot_interval_minutes,created_by,created_at,updated_at)VALUES(:date,1,NULL,NULL,NULL,:admin,:now,:now)
                ON DUPLICATE KEY UPDATE is_closed=1,created_by=VALUES(created_by),updated_at=VALUES(updated_at)");
            $stmt->execute(['date'=>$date,'admin'=>$adminId,'now'=>$now]);
        },true);
        Audit::log('close','booking_day',null,$old?:null,['date'=>$date,'closed'=>true,'appointments_preserved'=>count($appointments)]);
        return['success'=>true,'message'=>'این تاریخ برای رزرو جدید بسته شد.','day'=>$this->day($date)];
    }

    public function openDay(string$date,?int$adminId):array
    {
        $this->assertMutableDate($date);$old=$this->overrideForDate($date);
        if(!$old||(int)$old['is_closed']!==1)return['success'=>true,'message'=>'این تاریخ از قبل باز بود.','day'=>$this->day($date)];
        Database::transaction(function(PDO$pdo)use($date,$old):void{
            if($old['shift_start']!==null&&$old['shift_end']!==null)$pdo->prepare('UPDATE schedule_overrides SET is_closed=0,updated_at=:now WHERE override_date=:date')->execute(['now'=>date('Y-m-d H:i:s'),'date'=>$date]);
            else$pdo->prepare('DELETE FROM schedule_overrides WHERE override_date=:date')->execute(['date'=>$date]);
        },true);
        Audit::log('open','booking_day',null,$old,['date'=>$date,'closed'=>false]);
        return['success'=>true,'message'=>'بسته‌بودن این تاریخ برداشته شد.','day'=>$this->day($date)];
    }

    public function saveDateOverride(string$date,string$start,string$end,int$interval,bool$confirmed,?int$adminId):array
    {
        $this->assertMutableDate($date);ScheduleRules::validateShift($start,$end,$interval);
        $appointments=$this->appointmentsOutsideShift($date,$start,$end);
        if($appointments&&!$confirmed)return$this->confirmation('برخی رزروهای این تاریخ خارج از ساعت موقت قرار می‌گیرند. رزروها حذف نمی‌شوند.',$this->confirmationAppointments($appointments));
        $old=$this->overrideForDate($date);
        Database::transaction(function(PDO$pdo)use($date,$start,$end,$interval,$adminId):void{
            $now=date('Y-m-d H:i:s');$stmt=$pdo->prepare("INSERT INTO schedule_overrides(override_date,is_closed,shift_start,shift_end,slot_interval_minutes,created_by,created_at,updated_at)VALUES(:date,0,:start,:end,:interval,:admin,:now,:now)
                ON DUPLICATE KEY UPDATE is_closed=0,shift_start=VALUES(shift_start),shift_end=VALUES(shift_end),slot_interval_minutes=VALUES(slot_interval_minutes),created_by=VALUES(created_by),updated_at=VALUES(updated_at)");
            $stmt->execute(['date'=>$date,'start'=>$start,'end'=>$end,'interval'=>$interval,'admin'=>$adminId,'now'=>$now]);
        },true);
        Audit::log('update','booking_day',null,$old?:null,['date'=>$date,'start'=>$start,'end'=>$end,'interval'=>$interval,'appointments_preserved'=>count($appointments)]);
        return['success'=>true,'message'=>'ساعات موقت فقط برای این تاریخ ذخیره شد.','day'=>$this->day($date)];
    }

    public function resetDateOverride(string$date,bool$confirmed,?int$adminId):array
    {
        $this->assertMutableDate($date);$old=$this->overrideForDate($date);
        if(!$old)return['success'=>true,'message'=>'این تاریخ از برنامه هفتگی استفاده می‌کند.','day'=>$this->day($date)];
        $weekly=$this->weeklyShiftsForDate($date);$appointments=$this->appointmentsForDate($date);$affected=[];
        foreach($appointments as$a){$inside=false;foreach($weekly as$shift)if($a['start_time']>=$shift['shift_start']&&$a['end_time']<=$shift['shift_end']){$inside=true;break;}if(!$inside)$affected[]=$a;}
        if($affected&&!$confirmed)return$this->confirmation('بازگشت به برنامه هفتگی، چند رزرو موجود را خارج از ساعت نمایش می‌دهد. رزروها حذف نمی‌شوند.',$this->confirmationAppointments($affected));
        $this->pdo->prepare('DELETE FROM schedule_overrides WHERE override_date=:date')->execute(['date'=>$date]);
        Audit::log('reset','booking_day',null,$old,['date'=>$date,'source'=>'weekly','appointments_preserved'=>count($affected)]);
        return['success'=>true,'message'=>'استثنای این تاریخ حذف و برنامه هفتگی فعال شد.','day'=>$this->day($date)];
    }

    public function copyDateToNextWeek(string$date,bool$confirmed,?int$adminId):array
    {
        $this->assertMutableDate($date);$target=(new DateTimeImmutable($date,$this->timezone))->add(new DateInterval('P7D'))->format('Y-m-d');$this->assertMutableDate($target);
        $source=$this->effectiveSchedule($date);$targetAppointments=$this->appointmentsForDate($target);$affected=[];
        if($source['closed']||!$source['shifts'])$affected=$targetAppointments;
        else{$shift=$source['shifts'][0];$affected=$this->appointmentsOutsideShift($target,(string)$shift['shift_start'],(string)$shift['shift_end']);}
        if($affected&&!$confirmed)return$this->confirmation('اعمال این برنامه روی هفته بعد، با رزروهای موجود مقصد سازگار نیست. رزروها حذف نمی‌شوند.',$this->confirmationAppointments($affected));
        if($source['closed']||!$source['shifts'])$this->closeDay($target,true,$adminId);
        else{$shift=$source['shifts'][0];$this->saveDateOverride($target,(string)$shift['shift_start'],(string)$shift['shift_end'],(int)$shift['slot_interval_minutes'],true,$adminId);}
        Audit::log('copy','booking_day',null,['date'=>$date],['target_date'=>$target,'appointments_preserved'=>count($affected)]);
        return['success'=>true,'message'=>'برنامه این تاریخ روی همان روز در هفته بعد اعمال شد.','target_date'=>$target,'day'=>$this->day($date)];
    }

    private function normalizeDays(mixed$input):array
    {
        if(!is_array($input))throw new RuntimeException('برنامه روزهای هفته ارسال نشده است.');$result=[];
        for($day=0;$day<=6;$day++){
            $row=$input[(string)$day]??$input[$day]??null;
            if(!is_array($row))throw new RuntimeException('اطلاعات '.Jalali::WEEKDAYS[$day].' کامل نیست.');
            $result[$day]=$this->normalizeDay($row,$day);
        }
        return$result;
    }

    private function normalizeDay(array $row,int $day):array
    {
        $active=filter_var($row['active']??false,FILTER_VALIDATE_BOOLEAN);
        $interval=$this->positiveInteger($row['interval']??null,'فاصله '.Jalali::WEEKDAYS[$day]);
        $mode=(string)($row['mode']??(!empty($row['second_start'])||count((array)($row['shifts']??[]))>1?'split':'single'));
        if(!in_array($mode,['single','split'],true))throw new RuntimeException(Jalali::WEEKDAYS[$day].': نوع برنامه معتبر نیست.');
        $rawShifts=is_array($row['shifts']??null)?array_values($row['shifts']):[];
        if(!$rawShifts)$rawShifts=[['start'=>$row['start']??'','end'=>$row['end']??'']];
        if($mode==='split'&&count($rawShifts)<2)$rawShifts[]=['start'=>$row['second_start']??'','end'=>$row['second_end']??''];
        $required=$mode==='split'?2:1;$shifts=[];
        foreach(array_slice($rawShifts,0,$required)as$shift){
            if(!is_array($shift))throw new RuntimeException(Jalali::WEEKDAYS[$day].': بازه کاری کامل نیست.');
            $start=trim((string)($shift['start']??''));$end=trim((string)($shift['end']??''));
            try{ScheduleRules::validateShift($start,$end,$interval);}catch(RuntimeException$e){throw new RuntimeException(Jalali::WEEKDAYS[$day].': '.$e->getMessage());}
            $shifts[]=['start'=>$start,'end'=>$end];
        }
        usort($shifts,static fn(array$a,array$b):int=>strcmp($a['start'],$b['start']));
        if(count($shifts)>1&&$shifts[0]['end']>$shifts[1]['start'])throw new RuntimeException(Jalali::WEEKDAYS[$day].': دو بازه کاری نباید هم‌پوشانی داشته باشند.');
        return[
            'active'=>$active,'mode'=>count($shifts)>1?'split':'single','shifts'=>$shifts,
            'start'=>$shifts[0]['start'],'end'=>$shifts[0]['end'],
            'second_start'=>$shifts[1]['start']??null,'second_end'=>$shifts[1]['end']??null,
            'interval'=>$interval,
        ];
    }

    private function positiveInteger(mixed$value,string$label):int
    {
        if(is_int($value))$number=$value;elseif(is_string($value)&&preg_match('/^\d+$/',$value))$number=(int)$value;else throw new RuntimeException($label.' باید عدد صحیح مثبت باشد.');
        if($number<=0)throw new RuntimeException($label.' باید عدد صحیح مثبت باشد.');return$number;
    }

    private function appointmentsAffectedByWeekly(array$days,?array$onlyDays=null):array
    {
        $max=(new DateTimeImmutable(Helpers::today(),$this->timezone))->modify('+'.max(2,min(365,(int)Settings::get('advance_booking_days',60))).' days')->format('Y-m-d');
        $stmt=$this->pdo->prepare("SELECT id,tracking_code,appointment_date,start_time,end_time,status FROM appointments WHERE appointment_date>=:today AND appointment_date<=:max AND ".self::ACTIVE_APPOINTMENTS." ORDER BY appointment_date,start_time");
        $stmt->execute(['today'=>Helpers::today(),'max'=>$max]);$affected=[];
        foreach($stmt->fetchAll()as$a){
            $day=ScheduleRules::weekday((string)$a['appointment_date']);if($onlyDays!==null&&!in_array($day,$onlyDays,true))continue;
            $schedule=$days[$day]??null;$inside=false;
            if($schedule&&!empty($schedule['active']))foreach((array)($schedule['shifts']??[])as$shift){
                if($a['start_time']>=$shift['start']&&$a['end_time']<=$shift['end']){$inside=true;break;}
            }
            if(!$inside)$affected[]=['id'=>(int)$a['id'],'tracking_code'=>$a['tracking_code'],'date'=>$a['appointment_date'],'time'=>substr((string)$a['start_time'],0,5)];
        }
        return$affected;
    }

    private function effectiveSchedule(string$date):array
    {
        $override=$this->overrideForDate($date);
        if($override){
            if((int)$override['is_closed']===1){
                $displayShifts=$override['shift_start']!==null
                    ? [['shift_start'=>$override['shift_start'],'shift_end'=>$override['shift_end'],'slot_interval_minutes'=>(int)$override['slot_interval_minutes'],'source'=>'override']]
                    : $this->weeklyShiftsForDate($date);
                return['source'=>'override','closed'=>true,'shifts'=>$displayShifts,'override'=>$override];
            }
            if($override['shift_start']!==null)return['source'=>'override','closed'=>false,'shifts'=>[['shift_start'=>$override['shift_start'],'shift_end'=>$override['shift_end'],'slot_interval_minutes'=>(int)$override['slot_interval_minutes'],'source'=>'override']],'override'=>$override];
        }
        $shifts=(new AvailabilityService($this->pdo))->workingShifts($date);
        return['source'=>'weekly','closed'=>false,'shifts'=>$shifts,'override'=>null];
    }

    private function weeklyShiftForDate(string$date):?array
    {
        return $this->weeklyShiftsForDate($date)[0] ?? null;
    }

    private function weeklyShiftsForDate(string$date):array
    {
        $stmt=$this->pdo->prepare('SELECT shift_start,shift_end,COALESCE(slot_interval_minutes,60)AS slot_interval_minutes,\'weekly\' AS source FROM business_hours WHERE day_of_week=:day AND active=1 ORDER BY shift_start');
        $stmt->execute(['day'=>ScheduleRules::weekday($date)]);
        return $stmt->fetchAll();
    }

    private function overrideForDate(string$date):array|false
    {
        $stmt=$this->pdo->prepare('SELECT * FROM schedule_overrides WHERE override_date=:date LIMIT 1');$stmt->execute(['date'=>$date]);return$stmt->fetch();
    }

    private function appointmentsForDate(string$date):array
    {
        $stmt=$this->pdo->prepare("SELECT a.id,a.tracking_code,a.start_time,a.end_time,a.status,c.name AS customer_name,s.name AS service_name FROM appointments a JOIN customers c ON c.id=a.customer_id JOIN services s ON s.id=a.service_id WHERE a.appointment_date=:date AND a.".self::ACTIVE_APPOINTMENTS." ORDER BY a.start_time,a.id");$stmt->execute(['date'=>$date]);return$stmt->fetchAll();
    }

    private function appointmentsOutsideShift(string$date,string$start,string$end):array
    {
        return array_values(array_filter($this->appointmentsForDate($date),static fn(array$a):bool=>$a['start_time']<$start||$a['end_time']>$end));
    }

    private function blocksForDate(string$date):array
    {
        $stmt=$this->pdo->prepare('SELECT id,starts_at,ends_at,reason,block_type FROM blocked_times WHERE starts_at<:end AND ends_at>:start ORDER BY starts_at');$stmt->execute(['start'=>$date.' 00:00','end'=>$date.' 23:59:59']);return$stmt->fetchAll();
    }

    private function makeSlot(string$date,string$start,string$end,array$appointments,array$blocks,DateTimeImmutable$now,bool$offGrid):array
    {
        $slotStart=$date.' '.$start;$slotEnd=$date.' '.$end;$matchingAppointments=[];$matchingBlocks=[];
        foreach($appointments as$a)if($a['start_time']<$end&&$a['end_time']>$start)$matchingAppointments[]=['id'=>(int)$a['id'],'tracking_code'=>$a['tracking_code'],'customer_name'=>$a['customer_name'],'service_name'=>$a['service_name'],'start_time'=>substr((string)$a['start_time'],0,5),'end_time'=>substr((string)$a['end_time'],0,5),'status'=>$a['status']];
        foreach($blocks as$b)if($b['starts_at']<$slotEnd&&$b['ends_at']>$slotStart)$matchingBlocks[]=['id'=>(int)$b['id'],'type'=>$b['block_type'],'reason'=>$b['reason']];
        $isPast=new DateTimeImmutable($slotStart,$this->timezone)<=$now;$status=$matchingAppointments?'reserved':($matchingBlocks?'blocked':($isPast?'past':'available'));
        return['time'=>$start,'end_time'=>$end,'status'=>$status,'has_reservation'=>(bool)$matchingAppointments,'is_blocked'=>(bool)$matchingBlocks,'is_manual_block'=>(bool)array_filter($matchingBlocks,static fn(array$b):bool=>$b['type']==='slot'),'is_past'=>$isPast,'off_grid'=>$offGrid,'closed_by_day'=>false,'appointments'=>$matchingAppointments,'blocks'=>$matchingBlocks];
    }

    private function slotEnd(string$date,string$time,int$interval,string$boundary):string
    {
        $candidate=ScheduleRules::addMinutes($date,$time,$interval);return$candidate>$boundary?$boundary:$candidate;
    }

    private function normalizeTimes(array$times):array
    {
        $times=array_values(array_unique(array_map(static fn($v):string=>trim((string)$v),$times)));if(!$times)throw new RuntimeException('حداقل یک ساعت را انتخاب کنید.');if(count($times)>100)throw new RuntimeException('حداکثر ۱۰۰ ساعت را هم‌زمان انتخاب کنید.');foreach($times as$t)if(!ScheduleRules::isTime($t))throw new RuntimeException('یکی از ساعت‌های انتخاب‌شده معتبر نیست.');sort($times);return$times;
    }

    private function assertIsoDate(string$date):DateTimeImmutable
    {
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date,$this->timezone);if(!$parsed||$parsed->format('Y-m-d')!==$date)throw new RuntimeException('تاریخ انتخاب‌شده معتبر نیست.');return$parsed;
    }

    private function assertMutableDate(string$date):void
    {
        $this->assertIsoDate($date);if(!$this->withinMutationWindow($date))throw new RuntimeException('تغییر برنامه فقط از امروز تا پایان افق رزرو مجاز است.');
    }

    private function withinMutationWindow(string$date):bool
    {
        $parsed=$this->assertIsoDate($date);$today=new DateTimeImmutable(Helpers::today(),$this->timezone);$max=$today->modify('+'.max(2,min(365,(int)Settings::get('advance_booking_days',60))).' days');return$parsed>=$today&&$parsed<=$max;
    }

    private function confirmation(string$message,array$items):array
    {
        return['success'=>false,'requires_confirmation'=>true,'message'=>$message,'affected_count'=>count($items),'affected'=>array_slice($items,0,12)];
    }

    private function confirmationAppointments(array$appointments):array
    {
        return array_map(static fn(array$a):array=>['id'=>(int)$a['id'],'tracking_code'=>$a['tracking_code'],'time'=>substr((string)$a['start_time'],0,5),'customer_name'=>$a['customer_name']??null],$appointments);
    }

    private function countAppointmentsByDate(string$start,string$end):array
    {
        $stmt=$this->pdo->prepare("SELECT appointment_date,COUNT(*)AS total FROM appointments WHERE appointment_date>=:start AND appointment_date<:end AND ".self::ACTIVE_APPOINTMENTS." GROUP BY appointment_date");$stmt->execute(['start'=>$start,'end'=>$end]);$result=[];foreach($stmt->fetchAll()as$r)$result[$r['appointment_date']]=(int)$r['total'];return$result;
    }

    private function countBlocksByDate(string$start,string$end):array
    {
        $stmt=$this->pdo->prepare("SELECT substr(starts_at,1,10)AS block_date,COUNT(*)AS total FROM blocked_times WHERE starts_at<:end AND ends_at>=:start GROUP BY substr(starts_at,1,10)");$stmt->execute(['start'=>$start.' 00:00','end'=>$end.' 00:00']);$result=[];foreach($stmt->fetchAll()as$r)$result[$r['block_date']]=(int)$r['total'];return$result;
    }
}
