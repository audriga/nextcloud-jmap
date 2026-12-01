<?php

namespace OpenXPort\Mapper;

use OpenXPort\Jmap\Calendar\Calendar;

class NextcloudCalendarMapper extends AbstractMapper
{
    public function mapFromJmap($jmapData, $adapter)
    {
        $map = [];

        foreach ($jmapData as $id => $calendar) {
            $adapter->setCalendar([]);
            $adapter->setName($calendar->getName());
            $adapter->setDescription($calendar->getDescription());
            $adapter->setColor($calendar->getColor());
            $adapter->setShareWith($calendar->getShareWith());

            array_push($map, array($id => $adapter->getCalendarAsProperties()));
        }

        return $map;
    }

    public function mapToJmap($data, $adapter)
    {
        $list = [];

        foreach ($data as $calendar) {
            $adapter->setCalendar($calendar);

            $jmapCalendar = new Calendar();
            $jmapCalendar->setId((string)$adapter->getId());
            $jmapCalendar->setName($adapter->getName());
            $jmapCalendar->setDescription($adapter->getDescription());
            $jmapCalendar->setColor($adapter->getColor());
            $jmapCalendar->setSortOrder($adapter->getSortOrder());
            $jmapCalendar->setIsVisible($adapter->getIsVisible());
            $jmapCalendar->setShareWith($adapter->getShareWith());

            array_push($list, $jmapCalendar);
        }

        return $list;
    }
}
